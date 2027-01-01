# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-sky: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-sky (🌤 GhostSky: eigener Bluesky-Server, AT-Protocol-PDS, unter sky.<domain> – Tests: tools/tests/sky_root_test.sh)
# Eigene Umsetzung. Gelesen, nichts übernommen: github.com/bluesky-social/pds (README, compose.yaml, installer.sh, sample.env,
# ACCOUNT_MIGRATION.md, Stand 8b29654; MIT oder Apache-2.0, LICENSE.txt im Repo), atproto.com/guides/self-hosting und der Quelltext im
# Abbild (@atproto/pds 0.7.1, MIT/Apache-2.0). Der PDS selbst läuft als unverändertes offizielles Abbild; wir liefern ihn nicht mit.
#   Dienst   ghostnode-sky.service (Docker Compose), eigener Benutzer gn-sky, NUR 127.0.0.1:$SKY_PORT, ohne Capabilities,
#            schreibgeschützt, Speichergrenze; kein Caddy, kein Watchtower, kein Docker-Socket.
#   Daten    $SKY_DATA (SQLite + Blobs + Kontoschlüssel, 0700 gn-sky)
#   Geheim   $SKY_ENV (0600 root): JWT-Geheimnis, Verwaltungs-Passwort, PLC-Rotationsschlüssel – einmal auf dem Server erzeugt, nie neu,
#            nie auf dem Bildschirm, in Argumenten oder Protokollen. $SKY_PUBLIC (0640) enthält nur Adressen für die Webseite.
#   Konten   nur per Konsole (ghostnode sky konto …) direkt an 127.0.0.1. Von außen sind Kontoanlage, Einladungen, Verwaltung und
#            Namenswechsel in nginx gesperrt (403), Groß/Klein egal (der Dienst liest Methodennamen ohne Groß/Klein).
#   Liste    $SKY_KONTEN, je Zeile „kennung did status“: kennung = NAME (= NAME.sky.<domain>) oder ein ganzer fremder Handle (mit Punkt,
#            z. B. für ein umgezogenes Konto). Nur eigene Namen bekommen Zertifikat und nginx-Block. Status „alt“ = früherer eigener Name
#            eines umbenannten Kontos: bleibt für dieses Konto reserviert (Rückweg), wird nie an ein anderes vergeben.
#   Handle   „konto name KENNUNG NEUER-HANDLE“ (com.atproto.admin.updateAccountHandle). Ein fremder Handle nur, wenn er nachweislich auf
#            die DID zeigt (DNS-TXT _atproto.HANDLE oder /.well-known/atproto-did – z. B. „ghostnode links name“). Gelesen, nichts
#            übernommen: atproto.com/specs/handle (TXT geht vor HTTPS).
#   TLS      je Kontoname ein eigenes Zertifikat (Webroot); DNS: A-Einträge für sky.<domain> UND *.sky.<domain>.
#   Befehl   ghostnode sky [status|install|update|check|an|aus|konto …|remove [--ja] [--daten-loeschen]]
#            „konto abmelden NAME [--email=…]“ nach einer Übernahme; „passwort“ und „entsperren“ melden ebenfalls alles ab.
#   Wechsel  Versionswechsel sichert nach $SKY_VORHER; ohne Marke „gelungen“ wird nie weitergestartet, sondern zurückgespielt.
#   Zentrale „konto anlegen NAME --per-mail“ bzw. „passwort|abmelden NAME --per-mail“: ohne Terminal; ein Passwort wird nie angezeigt, sondern
#            zufällig gesetzt und verworfen – die Person bekommt die normale Zurücksetzen-Mail des Dienstes. Ohne Mailversand nichts geändert.
#            Die E-Mail-Adresse eines neuen Kontos holt „--email-auftrag=TICKET“ einmalig über tools/ghostsky.php (nie argv, nie Ausgabe).
#            Während des Wechsels (und solange er offen ist) zeigt nginx nur 503 – nichts Neues kann ankommen und später verloren gehen.
#            Eine Version, die nicht startet, wird gemerkt und übersprungen (von Hand: „ghostnode sky update --erneut“).
#            install/update: [--relay=URL[,URL]|aus] [--appview=URL --appview-did=DID]
# Neue Version: https://github.com/bluesky-social/pds lesen (Änderungen an pds.env/compose.yaml!), SKY_VERSION = Versions-Tag (0.4.x),
# SKY_DIGEST = Digest des Multi-Arch-Index: Token von https://ghcr.io/token?scope=repository:bluesky-social/pds:pull, dann
# GET https://ghcr.io/v2/bluesky-social/pds/manifests/<tag> → docker-content-digest (= sha256 der Antwort). Stand 0.4.7001 (2026-12-29).
SKY_VERSION=0.4.7001
SKY_DIGEST=sha256:3d8625e1294ccd4642fdc9a1e23eb6f502847e582f9599262761beaac57dbdfa
SKY_IMAGE_REPO=ghcr.io/bluesky-social/pds
SKY_PORT=18180                                    # nur 127.0.0.1
SKY_USER=gn-sky
SKY_UNIT=ghostnode-sky
SKY_PROJECT=ghostnode-sky
SKY_NAME=ghostnode-sky
SKY_UPLOAD_MB=100                                 # größte Datei (Bluesky-Videos bis 100 MB)
SKY_DIR=${SKY_DIR:-/opt/ghostnode/sky}
SKY_DATA=${SKY_DATA:-/var/lib/ghostnode-sky}
SKY_VORHER=${SKY_VORHER:-$SKY_DATA-vorher}
SKY_ENV=${SKY_ENV:-$CONF_DIR/sky.env}
SKY_PUBLIC=${SKY_PUBLIC:-$CONF_DIR/sky.public}
SKY_KONTEN=${SKY_KONTEN:-$CONF_DIR/sky.konten}
SKY_UNIT_DIR=${SKY_UNIT_DIR:-/etc/systemd/system}
SKY_NGINX_DIR=${SKY_NGINX_DIR:-/etc/nginx}
SKY_LE_LIVE=${SKY_LE_LIVE:-/etc/letsencrypt/live}
SKY_ACME=${SKY_ACME:-/var/www/letsencrypt}
SKY_HOOK=${SKY_HOOK:-$CONF_DIR/backup.d/sky.sh}
SKY_TTY=${SKY_TTY:-/dev/tty}
SKY_WAIT=${SKY_WAIT:-120}
# Kontonamen, die nur mit --reserviert angelegt werden (zusätzlich zur eigenen Liste des Dienstes)
SKY_RESERVIERT="abuse admin administrator api app blocked bot dns ftp ghost ghostbot ghostid ghostmail ghostnode ghostsky help hilfe hostmaster imap info kontakt legal mail mod moderation moderator nameserver news noreply official owner pds plc postmaster relay root security server sky smtp staff status support system team test verify webmaster www"

sky_env_val() { [ -f "$SKY_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$SKY_ENV" | tail -n 1; }   # nur lesen, nie ausführen
sky_image() { printf '%s:%s@%s' "$SKY_IMAGE_REPO" "$SKY_VERSION" "$SKY_DIGEST"; }
sky_compose() { printf '%s' "$SKY_DIR/docker-compose.yml"; }
sky_off() { [ -f "$SKY_DIR/aus" ]; }
sky_installed() { [ -f "$SKY_ENV" ] && [ -f "$(sky_compose)" ]; }
sky_current_image() { [ -f "$(sky_compose)" ] || return 0; sed -n 's/^    image: //p' "$(sky_compose)" | head -n 1; }
sky_dc() { docker compose -p "$SKY_PROJECT" -f "$(sky_compose)" "$@"; }
sky_host() { printf 'sky.%s' "$(printf '%s' "${DOMAIN:-}" | tr 'A-Z' 'a-z')"; }
sky_host_ok() { [[ "$(sky_host)" =~ ^sky\.[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "GhostSky braucht eine gültige Domain (setup.conf)."; }
sky_health() { curl -s -m 5 "http://127.0.0.1:$SKY_PORT/xrpc/_health" 2>/dev/null | grep -q '"version"'; }
sky_wait() { local i=0; while [ "$i" -lt "$SKY_WAIT" ] && ! sky_health; do sleep 1; i=$((i + 1)); done; sky_health; }
sky_ids() {
    SKY_UID=$(id -u "$SKY_USER" 2>/dev/null || true); SKY_GID=$(id -g "$SKY_USER" 2>/dev/null || true)
    [[ "$SKY_UID" =~ ^[1-9][0-9]{0,9}$ && "$SKY_GID" =~ ^[1-9][0-9]{0,9}$ ]] || die "Benutzer $SKY_USER fehlt oder ist root – nichts installiert."
}
sky_as() { ( cd / && runuser -u "$SKY_USER" -- "$@" ); }   # Dateien im Ordner des Dienstes nie als root verändern (Verknüpfungen); „cd /“: der Aufrufordner ist oft nur für root
sky_write() {   # sky_write DATEI MODUS BESITZER < Inhalt – atomar
    local f=$1 tmp
    tmp=$(mktemp "$(dirname "$f")/.sky.XXXXXX") || die "Kann $(dirname "$f") nicht beschreiben."
    chmod 600 "$tmp"
    cat > "$tmp" && [ -s "$tmp" ] || { rm -f "${tmp:?}"; die "$f ließ sich nicht schreiben (Platte voll?) – die alte Datei bleibt."; }
    chmod "$2" "$tmp"; chown "$3" "$tmp" 2>/dev/null || true
    if [ -f "$f" ] && cmp -s "$tmp" "$f"; then rm -f "${tmp:?}"; chmod "$2" "$f"; chown "$3" "$f" 2>/dev/null || true; return 0; fi
    mv -f "$tmp" "$f"
}

# ---- Einstellungen
sky_opt() { local a v=''; for a in "${ARGS[@]}"; do [[ "$a" == "--$1="* ]] && v=${a#--"$1"=}; done; printf '%s' "$v"; }
sky_url_ok() { [[ "$1" =~ ^https://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$ ]]; }
sky_relay() {   # --relay= > gespeichert > bsky.network; „aus“ = keine Meldung an ein Relay
    local r u
    r=$(sky_opt relay)
    if [ -z "$r" ]; then
        if [ -f "$SKY_ENV" ] && grep -q "^PDS_CRAWLERS=" "$SKY_ENV"; then sky_env_val PDS_CRAWLERS; return 0; fi
        r=https://bsky.network
    fi
    [[ "$r" != *[[:space:]]* ]] || die "Ungültige Relay-Adresse: keine Leerzeichen oder Zeilenumbrüche (mehrere mit Komma)."
    [ "$r" = aus ] && return 0
    for u in ${r//,/ }; do sky_url_ok "$u" || die "Ungültige Relay-Adresse: $u (https://name, mehrere mit Komma, oder „aus“)"; done
    printf '%s' "$r"
}
sky_appview() {   # setzt SKY_AV_URL und SKY_AV_DID (nur gemeinsam änderbar)
    local u d
    u=$(sky_opt appview); d=$(sky_opt appview-did)
    if [ -n "$u$d" ]; then [ -n "$u" ] && [ -n "$d" ] || die "--appview= und --appview-did= nur zusammen."; fi
    [ -n "$u" ] || u=$(sky_env_val PDS_BSKY_APP_VIEW_URL); [ -n "$d" ] || d=$(sky_env_val PDS_BSKY_APP_VIEW_DID)
    [ -n "$u" ] || u=https://api.bsky.app; [ -n "$d" ] || d=did:web:api.bsky.app
    sky_url_ok "$u" || die "Ungültige AppView-Adresse: $u"
    [[ "$d" =~ ^did:(web:[a-z0-9.-]+|plc:[a-z2-7]{24})$ ]] || die "Ungültige AppView-DID: $d"
    SKY_AV_URL=$u; SKY_AV_DID=$d
}
sky_urlenc() { GN_SKY_V=$1 python3 -I -c 'import os, urllib.parse; print(urllib.parse.quote(os.environ["GN_SKY_V"], safe=""), end="")'; }   # Wert nie in argv
sky_mail() {   # Mailversand wie die übrigen Dienste: eigene Mailcow (umgeschaltet, no-reply@), sonst SMTP_* der Einrichtung → SKY_SMTP_URL, SKY_SMTP_FROM (beide leer = ohne Mail)
    local host=${SMTP_HOST:-} port=${SMTP_PORT:-587} from auth='' hd pw
    SKY_SMTP_URL=''; SKY_SMTP_FROM=''
    if declare -F mcow_live >/dev/null && mcow_live && declare -F mcow_env_get >/dev/null; then
        pw=$(mcow_env_get MCOW_NOREPLY_PASS); hd=$( mcow_load; printf '%s %s' "$MCOW_HOST" "$MCOW_DOMAIN" )
        if [[ "$pw" =~ ^[A-Za-z0-9]{24,128}$ && "$hd" =~ ^[A-Za-z0-9.-]+\ [A-Za-z0-9.-]+$ ]]; then
            SKY_SMTP_FROM="no-reply@${hd#* }"; SKY_SMTP_URL="smtp://$(sky_urlenc "$SKY_SMTP_FROM"):$pw@${hd%% *}:587/?requireTLS=true"
            return 0
        fi
    fi
    [ -n "$host" ] || return 0
    case "$host" in localhost|127.*|::1) warn "GhostSky: Mailserver „$host“ ist aus dem Container nicht erreichbar – ohne Mail (kein „Passwort vergessen“)."; return 0 ;; esac
    [[ "$host" =~ ^[A-Za-z0-9.-]+$ && "$port" =~ ^[0-9]{1,5}$ ]] || { warn "GhostSky: SMTP-Angaben ungültig – ohne Mail."; return 0; }
    from=${SMTP_FROM:-noreply@$DOMAIN}
    [[ "$from" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+$ ]] || { warn "GhostSky: Absenderadresse ungültig – ohne Mail."; return 0; }
    [ -z "${SMTP_USER:-}" ] || auth="$(sky_urlenc "$SMTP_USER"):$(sky_urlenc "${SMTP_PASS:-}")@"
    if [ "$port" = 465 ]; then SKY_SMTP_URL="smtps://$auth$host:465"; else SKY_SMTP_URL="smtp://$auth$host:$port/?requireTLS=true"; fi
    SKY_SMTP_FROM=$from
}
sky_secrets() {   # vorhandene Schlüssel behalten; neu nur, solange noch keine Daten da sind
    SKY_JWT=$(sky_env_val PDS_JWT_SECRET); SKY_ADMINPW=$(sky_env_val PDS_ADMIN_PASSWORD); SKY_PLCKEY=$(sky_env_val PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX)
    if [[ "$SKY_JWT" =~ ^[0-9a-f]{64}$ && "$SKY_ADMINPW" =~ ^[0-9a-f]{48}$ && "$SKY_PLCKEY" =~ ^[0-9a-f]{64}$ ]]; then return 0; fi
    [ ! -f "$SKY_DATA/account.sqlite" ] && [ -z "$SKY_PLCKEY" ] || die "GhostSky: Daten sind da, aber die Schlüssel in $SKY_ENV fehlen oder sind beschädigt – aus dem Backup zurückholen (ROOTSERVER.md). NICHTS neu erzeugt: ohne den alten PLC-Rotationsschlüssel sind die Konten nicht mehr änderbar."
    SKY_JWT=$(openssl rand -hex 32 2>/dev/null || true); SKY_ADMINPW=$(openssl rand -hex 24 2>/dev/null || true)
    # secp256k1-Schlüssel wie im offiziellen Installer: die 32 Byte nach dem DER-Kopf
    SKY_PLCKEY=$(openssl ecparam -name secp256k1 -genkey -noout -outform DER 2>/dev/null | tail -c +8 | head -c 32 | od -An -v -tx1 | tr -d ' \n' || true)
    [[ "$SKY_JWT" =~ ^[0-9a-f]{64}$ && "$SKY_ADMINPW" =~ ^[0-9a-f]{48}$ && "$SKY_PLCKEY" =~ ^[0-9a-f]{64}$ ]] || die "GhostSky: Schlüssel ließen sich nicht erzeugen (openssl) – nichts geändert."
}
sky_env_text() {   # sky_env_text HOST RELAY – Format VAR='wert' (Docker Compose liest einfache Anführungszeichen wörtlich)
    local v
    echo "# erzeugt von ghostnode-root.sh – GhostSky. GEHEIM (0600 root). Nie von Hand ändern oder löschen: ohne PLC-Rotationsschlüssel sind die Konten verloren. Den Sitzungsschlüssel (JWT) erneuert nur das Script beim Abmelden."
    for v in "PDS_HOSTNAME=$1" "PDS_PORT=3000" "PDS_JWT_SECRET=$SKY_JWT" "PDS_ADMIN_PASSWORD=$SKY_ADMINPW" \
        "PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX=$SKY_PLCKEY" "PDS_DATA_DIRECTORY=/pds" "PDS_BLOBSTORE_DISK_LOCATION=/pds/blocks" \
        "PDS_BLOB_UPLOAD_LIMIT=$((SKY_UPLOAD_MB * 1048576))" "PDS_DID_PLC_URL=https://plc.directory" \
        "PDS_BSKY_APP_VIEW_URL=$SKY_AV_URL" "PDS_BSKY_APP_VIEW_DID=$SKY_AV_DID" \
        "PDS_REPORT_SERVICE_URL=https://mod.bsky.app" "PDS_REPORT_SERVICE_DID=did:plc:ar7c4by46qjdydhdevvrndac" "PDS_CRAWLERS=$2" \
        "PDS_INVITE_REQUIRED=true" "PDS_RATE_LIMITS_ENABLED=true" "PDS_SERVICE_NAME=GhostSky" "PDS_HOME_URL=https://$DOMAIN/" \
        "PDS_PRIVACY_POLICY_URL=https://$DOMAIN/datenschutz.php" "LOG_ENABLED=true" "LOG_LEVEL=warn"; do
        case "$v" in *"'"*|*$'\n'*) die "GhostSky: ungültiges Zeichen in ${v%%=*}." ;; esac
        printf "%s='%s'\n" "${v%%=*}" "${v#*=}"
    done
    if [ -n "$SKY_SMTP_URL" ]; then printf "PDS_EMAIL_SMTP_URL='%s'\nPDS_EMAIL_FROM_ADDRESS='%s'\n" "$SKY_SMTP_URL" "$SKY_SMTP_FROM"; fi
}
sky_public_text() {   # sky_public_text HOST RELAY – ohne Geheimnisse, für Webseite (Status, Datenschutz)
    printf "# erzeugt von ghostnode-root.sh – GhostSky, keine Geheimnisse\nSKY_URL='https://%s'\nSKY_APPVIEW='%s'\nSKY_RELAY='%s'\nSKY_PLC='https://plc.directory'\n" "$1" "$SKY_AV_URL" "$2"
}
sky_compose_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostSky (AT-Protocol-PDS), nur 127.0.0.1:$SKY_PORT. Nicht von Hand ändern.
services:
  pds:
    image: $(sky_image)
    restart: on-failure   # Docker kann nach Absturz/Stromausfall trotzdem selbst starten – Schutz ist die geschlossene nginx-Seite, die Prüfung in $SKY_UNIT.service kommt dazu
    user: '$SKY_UID:$SKY_GID'
    env_file:
      - '$SKY_ENV'
    volumes:
      - '$SKY_DATA:/pds'
    ports:
      - '127.0.0.1:$SKY_PORT:3000'
    read_only: true
    tmpfs: ['/tmp:size=256m,mode=1777']
    cap_drop: [ALL]
    security_opt: ['no-new-privileges:true']
    mem_limit: 1g
    pids_limit: 256
    logging:
      driver: json-file
      options: {max-size: '10m', max-file: '3'}
EOF
}
sky_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostSky (Docker Compose, Projekt $SKY_PROJECT), nur 127.0.0.1:$SKY_PORT
[Unit]
Description=GhostSky (eigener Bluesky-Server)
After=docker.service network-online.target
Requires=docker.service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$SKY_DIR
# Nie starten, solange ein Versionswechsel offen ist oder die Datenbank zu vorhandenen Konten fehlt (sonst entstünde eine leere): ghostnode sky update
ExecStartPre=/bin/sh -c 'if [ -f $SKY_VORHER/daten.tar ] && [ ! -f $SKY_VORHER/gelungen ]; then echo "Versionswechsel offen: ghostnode sky update" >&2; exit 1; fi'
ExecStartPre=/bin/sh -c 'if [ -s $SKY_KONTEN ] && [ ! -f $SKY_DATA/account.sqlite ]; then echo "Datenbank fehlt: siehe ROOTSERVER.md" >&2; exit 1; fi'
ExecStart=/usr/bin/docker compose -p $SKY_PROJECT -f $SKY_DIR/docker-compose.yml up -d --remove-orphans
ExecStop=/usr/bin/docker compose -p $SKY_PROJECT -f $SKY_DIR/docker-compose.yml down
TimeoutStartSec=600
TimeoutStopSec=120

[Install]
WantedBy=multi-user.target
EOF
}

# ---- Kontenliste (status: ok | gesperrt | alt | war | geloescht – gelöschte und frühere eigene Namen werden nie an andere vergeben;
#      „war“ merkt nur einen früheren fremden Handle (für den erneuten Aufruf), sperrt ihn aber für niemanden)
sky_konto_line() { [ -f "$SKY_KONTEN" ] || return 0; awk -v n="$1" '$1==n' "$SKY_KONTEN" | tail -n 1; }
sky_konto_alle() { [ -f "$SKY_KONTEN" ] || return 0; awk '$3=="ok" || $3=="gesperrt" {print $1}' "$SKY_KONTEN" | grep -E '^[a-z0-9.-]{3,253}$' || true; }
sky_konto_names() { sky_konto_alle | grep -E '^[a-z0-9-]{3,18}$' || true; }   # nur eigene Namen (ohne Punkt): Zertifikat + nginx-Block
sky_handle() { case "$1" in *.*) printf '%s' "$1" ;; *) printf '%s.%s' "$1" "$(sky_host)" ;; esac; }
sky_konto_set() {   # sky_konto_set KENNUNG DID STATUS
    { [ -f "$SKY_KONTEN" ] && awk -v n="$1" '$1!=n' "$SKY_KONTEN"; printf '%s %s %s\n' "$1" "$2" "$3"; } | sky_write "$SKY_KONTEN" 0600 root:root
}
sky_konto_umtragen() {   # sky_konto_umtragen ALT NEU DID STATUS – eine Schreiboperation; ein eigener alter Name bleibt als „alt“ reserviert
    {
        [ -f "$SKY_KONTEN" ] && awk -v a="$1" -v n="$2" '$1!=a && $1!=n' "$SKY_KONTEN"
        printf '%s %s %s\n' "$2" "$3" "$4"
        if [ "$1" != "$2" ]; then case "$1" in *.*) printf '%s %s war\n' "$1" "$3" ;; *) printf '%s %s alt\n' "$1" "$3" ;; esac; fi
    } | sky_write "$SKY_KONTEN" 0600 root:root
}
sky_konto_von_did() { [ -f "$SKY_KONTEN" ] || return 0; awk -v d="$1" '$2==d && ($3=="ok" || $3=="gesperrt") {print $1}' "$SKY_KONTEN" | tail -n 1; }   # aktuelle Kennung einer DID
sky_reserviert() { local r; for r in $SKY_RESERVIERT; do [ "$1" != "$r" ] || return 0; done; return 1; }
sky_name() {   # sky_name EINGABE RESERVIERT(0|1) → geprüfter neuer Name (klein) oder Abbruch
    local n LC_ALL=C
    n=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z'); n=${n%".$(sky_host)"}
    [[ "$n" =~ ^[a-z0-9][a-z0-9-]{1,16}[a-z0-9]$ ]] && [[ "$n" != *--* ]] \
        || die "Ungültiger Kontoname – 3 bis 18 Zeichen: a–z, 0–9, einzelne Bindestriche, nicht am Rand."
    if [ "${2:-0}" != 1 ] && sky_reserviert "$n"; then die "Der Name „$n“ ist reserviert (nur für eigene Projekt-Konten: --reserviert)."; fi
    printf '%s' "$n"
}
sky_kennung() {   # vorhandenes Konto ansprechen: eigener Name oder ganzer fremder Handle
    local n LC_ALL=C
    n=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z'); n=${n%".$(sky_host)"}
    if [[ "$n" == *.* ]]; then
        [[ "$n" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$ ]] || die "Ungültiger Handle."
    else [[ "$n" =~ ^[a-z0-9][a-z0-9-]{1,16}[a-z0-9]$ ]] || die "Ungültiger Kontoname."; fi
    printf '%s' "$n"
}

# ---- Passwort per Mail (Weg der Zentrale: nie ein Passwort auf den Bildschirm, in Argumente oder Protokolle)
sky_mail_an() { [ -n "$(sky_env_val PDS_EMAIL_SMTP_URL)" ]; }
sky_need_mail() { sky_mail_an || die "Ohne Mailversand geht das nicht (keine Zurücksetzen-Mail möglich) – SMTP bzw. Mailcow einrichten, dann: ghostnode sky update. Nichts geändert."; }
sky_web_mail() {   # sky_web_mail TICKET NAME → E-Mail-Adresse auf stdout (einmalig; tools/ghostsky.php als Web-Benutzer löscht den Eintrag dabei)
    [[ "$1" =~ ^[0-9a-f]{32}$ && "$2" =~ ^[a-z0-9-]{3,18}$ ]] && [ -f "${WEB_DIR:-/nonexistent}/tools/ghostsky.php" ] || return 1
    ( cd /tmp && setsid -w runuser -u "$APP_USER" -- timeout 60 php "$WEB_DIR/tools/ghostsky.php" mail "$1" "$2" </dev/null 2>/dev/null ) 200>&- 9>&-
}
sky_konto_email() {   # sky_konto_email → SKY_EMAIL = hinterlegte echte Adresse von SKY_DID, sonst leer (auch beim Platzhalter NAME@sky.<domain>)
    local e
    SKY_EMAIL=''
    sky_api GET "com.atproto.admin.getAccountInfo?did=$SKY_DID" admin
    e=$(sky_json email); SKY_BODY=''
    [ "$SKY_CODE" = 200 ] && sky_mail_ok "$e" || return 1
    [ "$(printf '%s' "${e##*@}" | tr 'A-Z' 'a-z')" != "$(sky_host)" ] || return 1
    SKY_EMAIL=$e
}
sky_mail_ausgang() {   # Text nach gescheitertem sky_reset_mail – ohne Antwort (000) ist nicht bekannt, ob die Mail rausging
    if [ "$SKY_CODE" = 000 ]; then printf 'Ausgang unklar – die Mail kann trotzdem noch kommen'; else printf 'die Zurücksetzen-Mail ging nicht raus (%s)' "$(sky_fehler)"; fi
}
sky_reset_mail() {   # sky_reset_mail ADRESSE – die normale „Passwort vergessen“-Mail des Dienstes (Adresse über stdin)
    sky_api POST com.atproto.server.requestPasswordReset offen < <(printf '{"email":"%s"}' "$1")
    SKY_BODY=''
    [ "$SKY_CODE" = 200 ]
}

# ---- Zugriff auf den Dienst (nur 127.0.0.1; Verwaltungs-Passwort über eine 0600-Datei, Daten über stdin – nie argv)
sky_api() {   # sky_api METHODE NSID admin|offen [< JSON] → HTTP-Code in SKY_CODE, Antwort in SKY_BODY
    local cfg out data=()
    cfg=$(mktemp) && out=$(mktemp) || die "Kein temporärer Platz."
    chmod 600 "$cfg" "$out"
    [ "$3" != admin ] || printf 'user = "admin:%s"\n' "$(sky_env_val PDS_ADMIN_PASSWORD)" > "$cfg"
    [ "$1" != POST ] || data=(-H 'Content-Type: application/json' --data-binary @-)
    SKY_CODE=$(curl -s -m 30 -o "$out" -w '%{http_code}' --config "$cfg" -X "$1" "${data[@]}" "http://127.0.0.1:$SKY_PORT/xrpc/$2" 2>/dev/null) || SKY_CODE=000
    SKY_BODY=$(cat "$out" 2>/dev/null || true); rm -f "${cfg:?}" "${out:?}"
}
sky_json() { printf '%s' "$SKY_BODY" | python3 -I -c 'import json, sys
try: v = json.load(sys.stdin).get(sys.argv[1], "")
except Exception: v = ""
print(v if isinstance(v, str) else "", end="")' "$1"; }
sky_fehler() {   # nie die Antwort selbst ausgeben; ein Code steht nur da, wenn er nicht 200 ist
    local e; e=$(sky_json error)
    [ "$SKY_CODE" != 200 ] || { printf 'unerwartete Antwort'; return 0; }
    printf 'HTTP %s%s' "$SKY_CODE" "$([[ "$e" =~ ^[A-Za-z]{1,40}$ ]] && printf ' %s' "$e")"
}

# ---- Zertifikate + nginx
sky_has_cert() { [ -s "$SKY_LE_LIVE/$1/fullchain.pem" ] && [ -s "$SKY_LE_LIVE/$1/privkey.pem" ]; }
sky_cert() {
    local host=$1 out
    sky_has_cert "$host" && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host."; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host."; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$SKY_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig?"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
sky_cert_remove() {   # nur ein Zertifikat, das allein für diese Adresse gilt und nirgends sonst benutzt wird
    local host=$1 pem="$SKY_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | sort -u || true)
    used=$(grep -RlF "/live/$host/" "$SKY_NGINX_DIR/sites-enabled" "$SKY_NGINX_DIR/conf.d" 2>/dev/null | head -n 1 || true)
    if [ "$names" = "DNS:$host" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt (geteilt oder nicht eindeutig)"; fi
}
sky_nginx_head() {   # sky_nginx_head HOST-ZERTIFIKAT SERVERNAME – Kopf eines TLS-Blocks
    local v6='' hsts
    [ -s /proc/net/if_inet6 ] && v6=1
    hsts="max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')"
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $2;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $SKY_LE_LIVE/$1/fullchain.pem;"; echo "    ssl_certificate_key $SKY_LE_LIVE/$1/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"$hsts\" always;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$SKY_NAME.error.log crit;"
}
sky_nginx_proxy() {
    echo "        proxy_pass http://127.0.0.1:$SKY_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
}
sky_nginx_conf() {   # sky_nginx_conf an|aus → vhost; ohne Zertifikat nur ACME + 503 (nie unverschlüsselt)
    local host v6='' n
    host=$(sky_host)
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – 🌤 GhostSky für $host (nicht von Hand ändern, „ghostnode sky update“ schreibt neu)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host *.$host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    location /.well-known/acme-challenge/ { root $SKY_ACME; }"
    if [ "$1" = an ] && sky_has_cert "$host"; then echo "    location / { return 404; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    sky_has_cert "$host" || return 0
    if [ "$1" != an ]; then sky_nginx_head "$host" "$host *.$host"; echo "    location / { return 503; }"; echo "}"; return 0; fi
    sky_nginx_head "$host" "$host"
    echo "    client_max_body_size $((SKY_UPLOAD_MB + 1))m;"
    # nginx prüft die aufgelöste Adresse, der Dienst bekommt die ursprüngliche – deshalb nur eindeutige Schreibweisen
    cat <<'EOF'
    if ($request_uri ~ "^[^?]*(%|//|\\\\|;|#|/\.\.?(/|\?|$))") { return 400; }
    # Konten nur per Konsole: Anlage, Einladungen, Verwaltung und Namenswechsel von außen gesperrt (Groß/Klein egal)
    location ~* "^/xrpc/com\.atproto\.server\.(createAccount|createInviteCodes?|reserve[a-z]*)" { return 403; }
    location ~* "^/xrpc/internal\." { return 403; }
    location ~* "^/xrpc/com\.atproto\.admin\." { return 403; }
    location ~* "^/xrpc/com\.atproto\.identity\.updateHandle" { return 403; }
    location ~* "^/@atproto/oauth-provider/~api/(sign-up|update-handle)" { return 403; }
    location ~* "^/(tls-check|metrics)" { return 404; }
EOF
    echo "    location = /xrpc/com.atproto.sync.subscribeRepos {"; sky_nginx_proxy
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "        proxy_buffering off;"
    echo "        proxy_read_timeout 1d;"
    echo "        proxy_send_timeout 1d;"
    echo "    }"
    echo "    location / {"; sky_nginx_proxy
    echo "        proxy_set_header Upgrade \"\";"            # Protokollwechsel nur beim Datenstrom (subscribeRepos)
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_request_buffering off;"
    echo "        proxy_read_timeout 10m;"
    echo "        proxy_send_timeout 10m;"
    echo "    }"
    echo "}"
    sky_nginx_head "$host" "*.$host"; echo "    location / { return 404; }"; echo "}"   # unbekannte Unteradressen
    while IFS= read -r n; do
        [ -n "$n" ] && sky_has_cert "$n.$host" || continue
        sky_nginx_head "$n.$host" "$n.$host"
        echo "    location = /.well-known/atproto-did {"; sky_nginx_proxy; echo "    }"
        echo "    location / { return 404; }"
        echo "}"
    done < <({ sky_konto_names; [ -z "${SKY_NEU:-}" ] || printf '%s\n' "$SKY_NEU"; } | awk '!x[$0]++')   # SKY_NEU: Nachweis schon vor einem Namenswechsel
}
sky_nginx() {   # sky_nginx an|aus – vhost schreiben, prüfen, bei Fehler zurücknehmen
    local f="${SKY_NGINX_DIR:?}/sites-available/${SKY_NAME:?}.conf" l="${SKY_NGINX_DIR:?}/sites-enabled/${SKY_NAME:?}.conf" bak='' why art=$1 NGINX_RELOAD_OK=1
    if [ "$art" = an ] && sky_offen; then warn "GhostSky: Versionswechsel offen – von außen bleibt 503."; art=aus; fi
    command -v nginx >/dev/null || { warn "GhostSky: nginx fehlt – zuerst: ghostnode install"; return 1; }
    install -d -m 0755 "$SKY_NGINX_DIR/sites-available" "$SKY_NGINX_DIR/sites-enabled" "$SKY_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    sky_nginx_conf "$art" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "${l:?}" "${f:?}"; fi
        warn "GhostSky: nginx-Konfiguration fehlerhaft – zurückgenommen: $why"; return 1
    fi
    [ -z "$bak" ] || rm -f "${bak:?}"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostSky: nginx ließ sich nicht neu laden."; return 1; }
    [ "$NGINX_RELOAD_OK" != 0 ] || return 1
}

# ---- Backup
sky_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner, $DW = Ordner für Zwischenkopien); gelesen als Dienst-Benutzer
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: GhostSky (Datenbanken, Blobs, Kontoschlüssel; dazu die Server-Schlüssel)
if [ -d $SKY_DATA ]; then
    sky_dw=\${DW:-/var/backups/ghostnode-arbeit}; sky_tmp=
    { install -d -m 0711 "\$sky_dw" && sky_tmp=\$(mktemp -d "\$sky_dw/.arbeit.XXXXXX") && chown $SKY_USER "\$sky_tmp" \\
      && ( cd / && runuser -u $SKY_USER -- python3 -I -c 'import os, sqlite3, sys, tarfile
root, tmp = sys.argv[1], sys.argv[2]
def add(tar, p):
    if os.path.islink(p) or p.endswith(("-wal", "-shm", "-journal")): return
    rel = os.path.relpath(p, root)
    if p.endswith(".sqlite"):
        c = os.path.join(tmp, "db")
        s = sqlite3.connect("file:" + p + "?mode=ro", uri=True); z = sqlite3.connect(c); s.backup(z); z.close(); s.close()
        tar.add(c, arcname=rel); os.unlink(c)
    else:
        try: tar.add(p, arcname=rel)
        except FileNotFoundError: pass
def walk(tar, top, skip):
    for d, dirs, files in os.walk(top):
        if d == root: dirs[:] = [x for x in dirs if x != skip]
        for n in sorted(files): add(tar, os.path.join(d, n))
with tarfile.open(fileobj=sys.stdout.buffer, mode="w|") as tar:
    walk(tar, root, "blocks")                       # zuerst Datenbanken und Kontoschlüssel
    walk(tar, os.path.join(root, "blocks"), None)   # Blobs zuletzt: alles, was die Datenbanken nennen, ist dann dabei
' $SKY_DATA "\$sky_tmp" ) > "\$W/sky-daten.tar" \\
      && chmod 600 "\$W/sky-daten.tar" && cp $SKY_ENV "\$W/sky.env" && chmod 600 "\$W/sky.env" \\
      && { [ ! -f $SKY_KONTEN ] || cp $SKY_KONTEN "\$W/sky.konten"; }; } \\
        || { echo "GhostSky-Backup fehlgeschlagen" >&2; SKY_BACKUP_FEHLER=1; }
    [ -z "\$sky_tmp" ] || rm -rf "\${sky_tmp:?}"
fi
EOF
}

# ---- Einrichten und Versionswechsel
sky_offen() { [ -f "$SKY_VORHER/daten.tar" ] && [ ! -f "$SKY_VORHER/gelungen" ]; }   # Versionswechsel ohne „gelungen“ → Sicherung zählt
sky_hat_blobs() { [ -n "$(find "$1/blocks" -type f -print -quit 2>/dev/null)" ]; }
sky_snapshot() {   # Dienst steht: Datenbanken + Kontoschlüssel (ohne Blobs, die kommen nur dazu) nach $SKY_VORHER; „daten.tar“ gibt es nur vollständig
    if sky_offen; then return 1; fi   # nie eine offene Sicherung überschreiben
    if [ -e "$SKY_VORHER" ]; then   # erst umbenennen, dann löschen: nie eine halb gelöschte Sicherung am alten Platz
        rm -rf "${SKY_VORHER:?}.alt"; mv -T "$SKY_VORHER" "$SKY_VORHER.alt" || return 1; rm -rf "${SKY_VORHER:?}.alt"
    fi
    install -d -m 0700 "$SKY_VORHER" && cp "$(sky_compose)" "$SKY_VORHER/docker-compose.yml" || return 1
    if sky_hat_blobs "$SKY_DATA"; then : > "$SKY_VORHER/blobs" || return 1; fi
    true \
        && tar -C "$SKY_DATA" --exclude=./blocks -cf "$SKY_VORHER/daten.tar.neu" . && chmod 600 "$SKY_VORHER/daten.tar.neu" \
        && mv "$SKY_VORHER/daten.tar.neu" "$SKY_VORHER/daten.tar"
}
sky_db_ok() {   # sky_db_ok ORDNER → account.sqlite da und unbeschädigt (als Dienst-Benutzer)
    sky_as python3 -I -c 'import os, sqlite3, sys
p = sys.argv[1]
if not os.path.isfile(p) or os.path.islink(p) or os.path.getsize(p) == 0: sys.exit(1)
c = sqlite3.connect("file:" + p + "?mode=rw", uri=True)
sys.exit(0 if c.execute("pragma integrity_check").fetchone()[0] == "ok" and c.execute("select count(*) from sqlite_master").fetchone()[0] > 0 else 1)' "$1/account.sqlite" >/dev/null 2>&1
}
sky_back_neu() {   # sky_back_neu ORDNER – Sicherung dorthin entpacken, prüfen, Blobs als feste Verweise dazu
    local neu=$1 quelle
    sky_as tar -C "$neu" -xf - < "$SKY_VORHER/daten.tar" || return 1
    sky_db_ok "$neu" || return 1
    # kein Platz doppelt, der alte Stand bleibt vollständig; nach einem Abbruch aus dem weggelegten Ordner
    quelle=$SKY_DATA; [ -d "$quelle/blocks" ] || quelle=$(cat "$SKY_VORHER/tausch" 2>/dev/null || echo "$SKY_DATA")
    if [ -d "$quelle/blocks" ]; then sky_as cp -al "$quelle/blocks" "$neu/blocks" || return 1; fi
    [ ! -f "$SKY_VORHER/blobs" ] || sky_hat_blobs "$neu" || { warn "GhostSky: vor dem Wechsel gab es Bilder/Videos, jetzt fehlen sie – nicht getauscht."; return 1; }
}
sky_back() {   # Sicherung in einen NEUEN Ordner entpacken und prüfen, erst dann per Umbenennen tauschen; der ersetzte Stand bleibt. SKY_DEFEKT=…
    local alt="$SKY_VORHER/docker-compose.yml" zeit neu
    SKY_DEFEKT=''
    [ -s "$SKY_VORHER/daten.tar" ] && [ -s "$alt" ] || return 1
    sky_dc down >/dev/null 2>&1 || return 1
    zeit=$(date +%Y%m%d-%H%M%S)-$$-$RANDOM
    neu=$SKY_DATA-neu-$zeit
    install -d -m 0700 "$neu" && chown "$SKY_USER:$SKY_USER" "$neu" 2>/dev/null || return 1
    sky_back_neu "$neu" || { rm -rf "${neu:?}"; return 1; }
    if [ -e "$SKY_DATA" ]; then
        SKY_DEFEKT=$SKY_DATA-defekt-$zeit
        printf '%s\n' "$SKY_DEFEKT" > "$SKY_VORHER/tausch" && mv -T "$SKY_DATA" "$SKY_DEFEKT" || { rm -rf "${neu:?}"; return 1; }
    fi
    mv -T "$neu" "$SKY_DATA" || { rm -rf "${neu:?}"; return 1; }
    cp "$alt" "$(sky_compose)" || return 1
    sky_dc up -d --remove-orphans >/dev/null 2>&1 || true
    sky_wait || return 1
    : > "$SKY_VORHER/gelungen"
}
sky_reopen() {   # nach gelungenem Zurückspielen (Marke gesetzt): Dienst gilt wieder als an, nginx öffnen
    rm -f "${SKY_DIR:?}/aus"
    svc enable "$SKY_UNIT" || true
    sky_nginx an || warn "GhostSky: nginx nicht geöffnet – ghostnode sky update"
}
sky_recover() {   # offener Versionswechsel (Abbruch oder gescheiterter Rückweg): zuerst zurückspielen, nie einfach weitermachen
    sky_offen || return 0
    warn "GhostSky: ein Versionswechsel wurde nicht abgeschlossen – die Sicherung unter $SKY_VORHER wird zurückgespielt."
    sky_back || die "GhostSky: Zurückspielen nicht möglich. NICHTS überschrieben oder gelöscht: Sicherung unter $SKY_VORHER, Daten unter $SKY_DATA${SKY_DEFEKT:+, ersetzter Stand unter $SKY_DEFEKT} – siehe ROOTSERVER.md."
    sky_reopen
    die "GhostSky: Stand vor dem Versionswechsel zurückgespielt und läuft wieder${SKY_DEFEKT:+ (ersetzter Stand aufbewahrt: $SKY_DEFEKT)}. Für die neue Version erneut ausführen."
}
sky_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    [ "${FRONT:-nginx}" = nginx ] || die "GhostSky braucht nginx vorne."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostSky braucht systemd."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Das PDS-Abbild gibt es nur für amd64/arm64." ;; esac
    [[ "$SKY_DIGEST" =~ ^sha256:[0-9a-f]{64}$ && "$SKY_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "GhostSky: Abbild nicht fest eingetragen (Version + Digest) – nichts installiert."
    sky_host_ok
    local free; free=$(df -Pk "${SKY_FREE_DIR:-/var}" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge 5242880 ] || die "Zu wenig freier Platz für GhostSky (mindestens 5 GB)."
}
sky_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar
    local host relay old='' oldf='' first=1 n a erneut=0 rest
    sky_installed && first=0
    if sky_off && [ "${SKY_AN:-0}" != 1 ]; then warn "GhostSky ist abgeschaltet – nichts geändert. Einschalten (mit Update): ghostnode sky an"; return 0; fi
    step "🌤 GhostSky – $(sky_host)"
    sky_preflight
    if sky_offen; then sky_ids; sky_recover; fi
    if [ -n "$(sky_konto_alle)" ] && [ ! -f "$SKY_DATA/account.sqlite" ]; then
        die "GhostSky: die Kontenliste nennt Konten, aber $SKY_DATA/account.sqlite fehlt – NICHT gestartet (sonst entstünde eine leere Datenbank). Daten aus Sicherung bzw. Backup zurückholen (ROOTSERVER.md)."
    fi
    old=$(sky_current_image)
    local skip=0
    for a in "${ARGS[@]}"; do [ "$a" = --erneut ] && erneut=1; done
    if [ "$erneut" = 0 ] && [ -n "$old" ] && [ "$old" != "$(sky_image)" ] && [ "$(cat "$SKY_DIR/fehlversion" 2>/dev/null)" = "$(sky_image)" ]; then
        warn "GhostSky: Version $SKY_VERSION ist zuletzt nicht gestartet – übersprungen, die bisherige läuft weiter. Neuer Versuch: ghostnode sky update --erneut"
        rest=${old%@*}; skip=1
        local SKY_DIGEST=${old##*@} SKY_VERSION=${rest##*:}   # alles Weitere mit dem bisherigen Abbild
    fi
    host=$(sky_host)
    relay=$(sky_relay) || return 1
    sky_appview; sky_mail
    mstdn_docker                                   # Docker CE (feste Paketquelle mit Fingerabdruck, wie Panel/Mastodon) + Compose-Plugin
    if [ "$first" = 1 ]; then need_port "$SKY_PORT" docker-proxy; fi
    svc_user "$SKY_USER"; sky_ids
    sky_secrets
    install -d -m 0750 "$SKY_DIR" "$CONF_DIR" "$CONF_DIR/backup.d"
    # -R: nach einer Wiederherstellung gehören die Dateien noch root (chown -R folgt Verknüpfungen nicht)
    install -d -m 0700 "$SKY_DATA"; chown -R "$SKY_USER:$SKY_USER" "$SKY_DATA" 2>/dev/null || true
    # neues Abbild zuerst holen: scheitert das, bleibt alles wie es ist
    docker pull -q "$(sky_image)" >/dev/null 2>&1 || die "PDS-Abbild $SKY_VERSION ließ sich nicht laden – nichts geändert."
    if [ -n "$old" ] && [ "$old" != "$(sky_image)" ] && [ -f "$SKY_DATA/account.sqlite" ]; then
        step "GhostSky: Versionswechsel – zuerst sichern"
        # zuerst von außen zu: was die neue Version annimmt, ginge beim Zurückspielen verloren
        sky_nginx aus || { sky_nginx an || true; die "GhostSky: nginx ließ sich nicht auf Wartung stellen – nichts geändert."; }
        sky_dc down >/dev/null 2>&1 || { sky_nginx an || true; die "GhostSky ließ sich nicht anhalten – nichts geändert."; }
        sky_snapshot || { sky_dc up -d >/dev/null 2>&1 || true; sky_nginx an || true; die "GhostSky: Sicherung vor dem Versionswechsel nicht möglich – alte Version läuft weiter."; }
        oldf=$SKY_VORHER/docker-compose.yml
    fi
    local envtext
    envtext=$(sky_env_text "$host" "$relay") || die "GhostSky: Einstellungen ließen sich nicht erzeugen – nichts geschrieben."   # erst vollständig, dann schreiben
    printf '%s\n' "$envtext" | sky_write "$SKY_ENV" 0600 root:root
    sky_compose_text | sky_write "$(sky_compose)" 0640 root:root
    sky_unit_text | sky_write "$SKY_UNIT_DIR/$SKY_UNIT.service" 0644 root:root
    sky_public_text "$host" "$relay" | sky_write "$SKY_PUBLIC" 0640 "root:$APP_USER"
    chown "root:$APP_USER" "$CONF_DIR" 2>/dev/null || true; chmod 750 "$CONF_DIR"
    systemctl daemon-reload
    svc enable "$SKY_UNIT" || true
    sky_dc up -d --remove-orphans >/dev/null 2>&1 || true   # übernimmt neue Einstellungen bzw. neues Abbild (sky_wait prüft)
    if ! sky_wait; then
        if [ -n "$oldf" ]; then
            printf '%s\n' "$(sky_image)" > "$SKY_DIR/fehlversion"
            sky_back && { sky_reopen; die "GhostSky: Version $SKY_VERSION startet nicht – zurück auf die vorige samt Datenstand (ersetzter Stand aufbewahrt: ${SKY_DEFEKT:-–}; docker compose -p $SKY_PROJECT logs). Sie wird beim nächsten Update übersprungen (von Hand: ghostnode sky update --erneut)."; }
            die "GhostSky startet nicht, und der Rückweg ist gescheitert – nichts gelöscht: Sicherung unter $SKY_VORHER${SKY_DEFEKT:+, ersetzter Stand unter $SKY_DEFEKT} (ROOTSERVER.md)."
        fi
        die "GhostSky antwortet nicht auf 127.0.0.1:$SKY_PORT – docker compose -p $SKY_PROJECT -f $(sky_compose) logs"
    fi
    if [ -d "$SKY_VORHER" ]; then   # erst markieren, dann in einem Schritt wegräumen (ein Abbruch spielt nie den alten Stand über neue Daten)
        : > "$SKY_VORHER/gelungen"; rm -rf "${SKY_VORHER:?}.alt"; mv -T "$SKY_VORHER" "$SKY_VORHER.alt" && rm -rf "${SKY_VORHER:?}.alt"
    fi
    [ "$skip" = 1 ] || rm -f "${SKY_DIR:?}/fehlversion"   # die festgelegte Version läuft: eine alte Merkung gilt nicht mehr
    ok "läuft auf 127.0.0.1:$SKY_PORT (von außen nur über nginx)"
    sky_hook_text | sky_write "$SKY_HOOK" 0640 root:root
    rm -f "${SKY_DIR:?}/aus"
    sky_nginx an || return 1                         # zuerst Port 80 (Zertifikats-Prüfung), dann Zertifikate
    if dns_ok "$host"; then sky_cert "$host" || true
    else warn "GhostSky: $host zeigt (noch) nicht auf diesen Server – A-Einträge für $host und *.$host anlegen, dann: ghostnode sky update"; fi
    while IFS= read -r n; do   # nach Wiederherstellung/Neuaufbau: Zertifikate der Konten nachholen
        if [ -n "$n" ] && ! sky_has_cert "$n.$host" && dns_ok "$n.$host"; then sky_cert "$n.$host" || true; fi
    done < <(sky_konto_names)
    sky_nginx an || return 1
    if sky_has_cert "$host"; then ok "nginx: https://$host/ (Kontoanlage und Verwaltung von außen gesperrt)"
    else warn "nginx: $host noch ohne Zertifikat – nur 503"; fi
    [ -n "$SKY_SMTP_URL" ] || warn "Ohne Mailversand: kein „Passwort vergessen“ – neues Passwort dann mit „ghostnode sky konto passwort NAME“."
    if [ "$first" = 1 ]; then
        echo "  Weiter: ghostnode sky konto anlegen NAME"
        echo "  Sichere die Schlüssel: ghostnode backup (ohne den PLC-Rotationsschlüssel in $SKY_ENV sind Konten nicht rettbar)."
    fi
}

# ---- Konten
sky_need_running() {
    sky_installed || die "GhostSky ist nicht eingerichtet – zuerst: ghostnode sky install"
    if sky_off; then die "GhostSky ist abgeschaltet – zuerst: ghostnode sky an"; fi
    if sky_offen; then die "GhostSky: ein Versionswechsel ist offen – zuerst: ghostnode sky update"; fi
    sky_health || die "GhostSky antwortet nicht – ghostnode sky status"
}
sky_need_tty() {
    { { : >> "$SKY_TTY"; } 2>/dev/null && { [ "$SKY_TTY" != /dev/tty ] || [ -t 0 ]; }; } || die "Bitte direkt im Terminal ausführen – das Passwort wird nur dort einmal angezeigt."
}
sky_mail_ok() { [[ "$1" =~ ^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,24}$ ]]; }
sky_show_password() {   # sky_show_password HANDLE PASSWORT – nur auf das Terminal, nie stdout/Protokoll
    {
        printf '\n  Konto:    %s\n  Passwort: %s\n' "$1" "$2"
        printf '  Dieses Passwort wird nur jetzt angezeigt – bitte sofort ändern.\n'
        printf '  Beiträge, Profil, Likes und Follows sind öffentlich: keine 18+-Inhalte.\n'
        printf '  In der Bluesky-App: Anmelden → Anbieter ändern → „Eigener Anbieter“ → %s, dann Name und Passwort eingeben.\n\n' "$(sky_host)"
    } >> "$SKY_TTY"
}
sky_resolve() {   # sky_resolve HANDLE → DID auf stdout, wenn der Dienst den Handle kennt
    local d
    sky_api GET "com.atproto.identity.resolveHandle?handle=$1" offen
    d=$(sky_json did)
    [ "$SKY_CODE" = 200 ] && [[ "$d" =~ ^did:plc:[a-z2-7]{24}$ ]] && printf '%s' "$d"
}
sky_account_create() {   # sky_account_create HANDLE MAIL PASSWORT → SKY_CODE/SKY_BODY (frische Einladung, Daten nur über stdin)
    local code i d
    sky_api POST com.atproto.server.createInviteCode admin <<<'{"useCount":1}'
    code=$(sky_json code)
    [ "$SKY_CODE" = 200 ] && [[ "$code" =~ ^[a-z0-9-]{5,200}$ ]] || die "Einladung ließ sich nicht erzeugen ($(sky_fehler)) – nichts angelegt."
    sky_api POST com.atproto.server.createAccount offen < <(printf '{"handle":"%s","email":"%s","password":"%s","inviteCode":"%s"}' "$1" "$2" "$3" "$code")
    [ "$SKY_CODE" = 000 ] || return 0
    # keine Antwort (Zeitüberschreitung): das Konto kann trotzdem entstanden sein – nachsehen
    warn "Keine Antwort vom Dienst – prüfe, ob $1 entstanden ist …"
    for i in 1 2 3 4 5 6; do
        if d=$(sky_resolve "$1"); then SKY_CODE=200; SKY_BODY="{\"did\":\"$d\"}"; return 0; fi
        sleep 5
    done
    SKY_CODE=000; SKY_BODY=''
}
sky_konto_anlegen() {
    local name handle host mail='' pw did a fehler res=0 umweg='' per=0 ticket='' n
    for a in "${ARGS[@]}"; do
        case "$a" in --reserviert) res=1 ;; --per-mail) per=1 ;; --email-auftrag=*) ticket=${a#--email-auftrag=} ;; esac
    done
    [ -z "$ticket" ] || [ "$per" = 1 ] || die "--email-auftrag= nur zusammen mit --per-mail."
    if [ -n "$ticket" ]; then   # zuerst abholen (der Eintrag der Zentrale ist damit gelöscht, auch wenn gleich etwas scheitert)
        n=$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z')
        mail=$(sky_web_mail "$ticket" "$n") || mail=''
        [ -n "$mail" ] || die "Der Auftrag aus der Zentrale ist abgelaufen oder schon abgeholt – bitte dort erneut anlegen. Nichts angelegt."
    fi
    sky_need_running
    [ "$per" = 0 ] || sky_need_mail
    name=$(sky_name "${1:-}" "$res") || exit 1
    host=$(sky_host); handle=$name.$host
    [ -z "$(sky_konto_line "$name")" ] || die "Den Namen „$name“ gibt es schon (oder er war früher vergeben)."
    if did=$(sky_resolve "$handle"); then   # z. B. nach einer verlorenen Antwort: nie doppelt anlegen, sondern verwaltbar machen
        sky_konto_set "$name" "$did" ok; sky_nginx an || true
        die "$handle gibt es im Dienst schon – in die Kontenliste aufgenommen. Neues Passwort: ghostnode sky konto passwort $name"
    fi
    [ "$per" = 1 ] || sky_need_tty
    sky_has_cert "$host" || die "Noch kein Zertifikat für $host – DNS prüfen, dann: ghostnode sky update"
    dns_ok "$handle" || die "DNS fehlt: $handle zeigt nicht auf diesen Server. Nötig sind A-Einträge für $host UND *.$host – nichts angelegt."
    for a in "${ARGS[@]}"; do [ "$a" = --email-stdin ] && { IFS= read -r mail || true; }; done
    if [ -z "$mail" ] && [ "$per" = 0 ] && [ -t 0 ]; then read -r -p "  E-Mail für „Passwort vergessen“ (leer = keine): " mail || true; fi
    if [ "$per" = 1 ]; then   # die Mail ist der einzige Weg zum Passwort: echte Adresse Pflicht
        [ -n "$mail" ] && [ "$(printf '%s' "${mail##*@}" | tr 'A-Z' 'a-z')" != "$host" ] || die "Für --per-mail ist eine echte E-Mail-Adresse nötig – nichts angelegt."
    fi
    [ -n "$mail" ] || mail=$name@$host
    sky_mail_ok "$mail" || die "Ungültige E-Mail-Adresse – nichts angelegt."
    sky_cert "$handle" || die "Ohne Zertifikat für $handle kein Konto – nichts angelegt."
    pw=$(rand 20)
    sky_account_create "$handle" "$mail" "$pw"
    # Der Dienst führt eine eigene Sperrliste (z. B. team, support). Mit --reserviert: unter einem Übergangsnamen anlegen und
    # den Namen dann über die Verwaltung setzen (com.atproto.admin.updateAccountHandle erlaubt reservierte Namen).
    if [ "$res" = 1 ] && [ "$SKY_CODE" = 400 ] && [ "$(sky_json error)" = HandleNotAvailable ] && [ "$(sky_json message)" = 'Reserved handle' ]; then
        umweg=x$(openssl rand -hex 6)
        [[ "$umweg" =~ ^x[0-9a-f]{12}$ ]] || die "Kein Übergangsname – nichts angelegt."
        sky_account_create "$umweg.$host" "$mail" "$pw"
    fi
    [ "$per" = 1 ] || mail=''
    did=$(sky_json did)
    if [ "$SKY_CODE" != 200 ] || [[ ! "$did" =~ ^did:plc:[a-z2-7]{24}$ ]]; then
        pw=''; fehler=$(sky_fehler); SKY_BODY=''
        die "Konto ließ sich nicht anlegen ($fehler) – Name schon vergeben/reserviert oder E-Mail schon benutzt? Ohne Antwort: später erneut „konto anlegen $name“."
    fi
    SKY_BODY=''
    if [ -n "$umweg" ]; then
        sky_api POST com.atproto.admin.updateAccountHandle admin < <(printf '{"did":"%s","handle":"%s"}' "$did" "$handle")
        if [ "$SKY_CODE" != 200 ] && [ "$(sky_resolve "$handle" || true)" != "$did" ]; then
            fehler=$(sky_fehler); pw=''
            sky_api POST com.atproto.admin.deleteAccount admin < <(printf '{"did":"%s"}' "$did")
            die "Reservierter Name ließ sich nicht setzen ($fehler) – Übergangskonto wieder gelöscht."
        fi
    fi
    sky_konto_set "$name" "$did" ok
    [ "$per" = 1 ] || sky_show_password "$handle" "$pw"
    pw=''
    sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update"
    ok "Konto $handle angelegt ($did)"
    if [ "$per" = 1 ]; then
        sky_reset_mail "$mail" || { mail=''; die "Konto ist angelegt; $(sky_mail_ausgang). Sonst in der Zentrale „Passwort per Mail“ erneut wählen."; }
        mail=''
        ok "Mail zum Setzen des Passworts verschickt"
        echo "  Für die neue Person: Anbieter $host · Kontoname $handle"
        echo "  Der Code in der Mail gilt 15 Minuten, danach in der App „Passwort vergessen“ wählen."
        echo "  Beiträge sind öffentlich: keine 18+-Inhalte."
    fi
}
sky_konto_liste() {
    local n did st
    sky_installed || die "GhostSky ist nicht eingerichtet."
    if [ -z "$(sky_konto_alle)" ]; then echo "  Keine Konten – ghostnode sky konto anlegen NAME"; return 0; fi
    printf '  %-40s %-10s %s\n' Konto Zustand Kennung
    while read -r n did st; do
        [ "$st" = geloescht ] || [ "$st" = alt ] || [ "$st" = war ] || printf '  %-40s %-10s %s\n' "$(sky_handle "$n")" "$st" "$did"
    done < "$SKY_KONTEN"
}
sky_konto_did() {   # sky_konto_did KENNUNG → SKY_DID, SKY_STATUS; Abbruch, wenn es das Konto nicht gibt
    local line
    line=$(sky_konto_line "$1"); read -r _ SKY_DID SKY_STATUS <<<"$line"
    [ "${SKY_STATUS:-}" != alt ] && [ "${SKY_STATUS:-}" != war ] || die "Das Konto heißt nicht mehr so – jetzt: $(sky_konto_von_did "$SKY_DID") (ghostnode sky konto liste)"
    [[ "${SKY_DID:-}" =~ ^did:(plc:[a-z2-7]{24}|web:[a-z0-9.-]+)$ ]] && [ "${SKY_STATUS:-}" != geloescht ] || die "Kein solches Konto – ghostnode sky konto liste"
}
# ---- Handle ändern
sky_txt() {   # sky_txt NAME → je TXT-Eintrag eine Zeile; 1 = Abfrage nicht möglich
    local out
    command -v dig >/dev/null 2>&1 || command -v kdig >/dev/null 2>&1 || apt-get install -y -qq bind9-dnsutils >/dev/null 2>&1 || true
    if command -v dig >/dev/null 2>&1; then out=$(dig +short +time=5 +tries=2 TXT "$1" 2>/dev/null) || return 1
    elif command -v kdig >/dev/null 2>&1; then out=$(kdig +short +time=5 +retry=1 TXT "$1" 2>/dev/null) || return 1
    else return 1; fi
    printf '%s\n' "$out" | sed -n '/^"/{s/" "//g;s/^"//;s/"[[:space:]]*$//;p;}'
}
sky_handle_beweis() {   # sky_handle_beweis HANDLE DID – Abbruch, wenn der Handle nicht nachweislich auf die DID zeigt
    local h=$1 did=$2 recs dids='' out code body noetig
    noetig="Nötig ist dieser DNS-Eintrag – Typ TXT, Name: _atproto.$h  Wert: did=$did (Achtung: danach gilt ein A-Eintrag „*“ für diesen Namen nicht mehr – eigenen A-Eintrag anlegen)"
    if recs=$(sky_txt "_atproto.$h"); then
        dids=$(printf '%s\n' "$recs" | grep '^did=' | tr -d '\r' | sort -u || true)
    else warn "DNS-TXT ließ sich nicht abfragen – prüfe nur https://$h/.well-known/atproto-did"; fi
    if [ -n "$dids" ]; then   # TXT geht vor HTTPS: ein falscher Eintrag gewinnt immer
        [ "$(printf '%s\n' "$dids" | wc -l)" = 1 ] || die "Mehrere widersprüchliche TXT-Einträge unter _atproto.$h – nur einer darf bleiben. $noetig – nichts geändert."
        [ "$dids" = "did=$did" ] || die "Der TXT-Eintrag unter _atproto.$h zeigt auf eine andere Kennung. $noetig – nichts geändert."
        return 0
    fi
    out=$(curl -s -m 10 --proto =https --max-filesize 2048 -w '\n%{http_code}' "https://$h/.well-known/atproto-did" 2>/dev/null) || out=000
    code=${out##*$'\n'}; body=${out%$'\n'*}; body=${body//[$' \t\r\n']/}
    [ "$code" = 200 ] && [ "$body" = "$did" ] && return 0
    die "$h zeigt nicht nachweislich auf $did (kein TXT-Eintrag, https://$h/.well-known/atproto-did passt nicht). $noetig (oder unter der Kurz-Domain: ghostnode links name setzen … --did=$did) – nichts geändert."
}
sky_account_handle() {   # sky_account_handle DID → SKY_IST = aktueller Handle laut Dienst; ohne Subshell, damit SKY_CODE erhalten bleibt
    local h
    sky_api GET "com.atproto.admin.getAccountInfo?did=$1" admin
    h=$(sky_json handle); h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    SKY_IST=''
    [ "$SKY_CODE" = 200 ] && [[ "$h" =~ ^[a-z0-9.-]{3,253}$ ]] && SKY_IST=$h
}
sky_handle_ok() { local LC_ALL=C; [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$ ]] && [ ${#1} -le 253 ]; }
sky_konto_handle() {   # ghostnode sky konto name KENNUNG NEUER-HANDLE
    local alt neu=$2 host kurz='' handle ist fehler ans='' a ja=0 res=0 line zdid zst i neucert=0
    local SKY_IST='' SKY_NEU=''
    local use="Aufruf: ghostnode sky konto name KENNUNG NEUER-HANDLE [--ja] [--reserviert]"
    [ -n "$1" ] && [ -n "$neu" ] || die "$use"
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; [ "$a" = --reserviert ] && res=1; done
    host=$(sky_host)
    neu=$(printf '%s' "$neu" | tr 'A-Z' 'a-z'); neu=${neu#@}; neu=${neu%.}
    alt=$(sky_kennung "$1") || exit 1
    line=$(sky_konto_line "$alt"); read -r _ SKY_DID SKY_STATUS <<<"$line"
    if [ "${SKY_STATUS:-}" = alt ] || [ "${SKY_STATUS:-}" = war ]; then   # erneuter Aufruf mit der früheren Kennung
        alt=$(sky_konto_von_did "$SKY_DID"); [ -n "$alt" ] || die "Kein solches Konto – ghostnode sky konto liste"
    fi
    sky_konto_did "$alt"   # eine unbekannte Kennung (Tippfehler) bricht hier ab
    [ "$SKY_STATUS" != gesperrt ] || die "Das Konto ist gesperrt – zuerst entsperren: ghostnode sky konto entsperren $alt – nichts geändert."
    # Ziel: eigener Name (NAME oder NAME.sky.<domain>) oder ein fremder Handle
    case "$neu" in *".$host") kurz=${neu%".$host"} ;; *.*) ;; *) kurz=$neu ;; esac
    if [ -n "$kurz" ]; then
        read -r _ zdid _ <<<"$(sky_konto_line "$kurz")"
        [ -z "${zdid:-}" ] || [ "$zdid" = "$SKY_DID" ] || die "Den Namen „$kurz“ gibt es schon (oder er gehört einem anderen Konto) – nichts geändert."
        [ "${zdid:-}" != "$SKY_DID" ] || res=1   # der eigene frühere Name darf immer zurück
        kurz=$(sky_name "$kurz" "$res") || exit 1
        handle=$kurz.$host
    else
        sky_handle_ok "$neu" && [ "$neu" != "$host" ] || die "Ungültiger Handle – nichts geändert."
        read -r _ zdid zst <<<"$(sky_konto_line "$neu")"
        [ -z "${zdid:-}" ] || [ "$zdid" = "$SKY_DID" ] || [ "${zst:-}" = war ] || die "Den Handle „$neu“ führt schon ein anderes Konto – nichts geändert."
        handle=$neu; kurz=''
    fi
    local neuken=${kurz:-$handle}
    sky_account_handle "$SKY_DID"; ist=$SKY_IST
    [ -n "$ist" ] || die "Der Dienst nennt den Handle dieses Kontos nicht ($(sky_fehler)) – nichts geändert."
    if [ "$ist" != "$handle" ]; then
        if [ -n "$kurz" ]; then
            sky_has_cert "$host" || die "Noch kein Zertifikat für $host – ghostnode sky update"
            dns_ok "$handle" || die "DNS fehlt: $handle zeigt nicht auf diesen Server (A-Eintrag *.$host; hat der Name schon Einträge wie TXT, braucht er einen eigenen A-Eintrag) – nichts geändert."
        else sky_handle_beweis "$handle" "$SKY_DID"; fi
        echo "  Handle ändern: @$ist → @$handle"
        echo "  Follower und Beiträge bleiben. Alte Profil-Links mit dem alten Namen gehen danach nicht mehr."
        if [ "$ja" != 1 ]; then
            [ -t 0 ] || die "Bitte im Terminal bestätigen oder „--ja“."
            read -r -p "  Ändern? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
        fi
        if [ -n "$kurz" ]; then   # eigener Name: Zertifikat und Nachweis (nginx → Dienst) stehen, BEVOR das Verzeichnis geändert wird
            sky_has_cert "$handle" || neucert=1
            sky_cert "$handle" || die "Ohne Zertifikat für $handle kein Wechsel – nichts geändert."
            SKY_NEU=$kurz
            sky_nginx an || die "nginx nicht aktualisiert – Handle unverändert."
        fi
        sky_api POST com.atproto.admin.updateAccountHandle admin < <(printf '{"did":"%s","handle":"%s"}' "$SKY_DID" "$handle")
        if [ "$SKY_CODE" != 200 ]; then   # verlorene Antwort: beim Dienst nachsehen, nie raten
            fehler=$(sky_fehler)
            case "$SKY_CODE" in
                000|5??)   # der Dienst kann noch arbeiten: mehrmals nachsehen, nie „nicht geändert“ behaupten
                    for i in 1 2 3 4 5; do
                        sky_account_handle "$SKY_DID"; [ "$SKY_IST" != "$handle" ] || break
                        sleep 3
                    done
                    [ "$SKY_IST" = "$handle" ] || die "Ausgang unklar ($fehler) – Liste unverändert. Denselben Befehl noch einmal ausführen." ;;
                *)
                    sky_account_handle "$SKY_DID"
                    [ -n "$SKY_IST" ] || die "Ausgang unklar ($fehler) – Liste unverändert. Denselben Befehl noch einmal ausführen."
                    if [ "$SKY_IST" != "$handle" ]; then
                        if [ -n "$kurz" ]; then   # Nachweis wieder zurücknehmen
                            SKY_NEU=''; sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update"
                            [ "$neucert" = 0 ] || sky_cert_remove "$handle"
                        fi
                        die "Handle nicht geändert ($fehler)."
                    fi ;;
            esac
        fi
    else
        echo "  Der Dienst führt das Konto schon als @$handle – gleiche Liste, Zertifikat und nginx an."
        [ -z "$kurz" ] || sky_cert "$handle" || warn "Zertifikat für $handle fehlt noch – später erneut ausführen."
    fi
    SKY_NEU=''
    sky_konto_umtragen "$alt" "$neuken" "$SKY_DID" "$SKY_STATUS" || die "Kontenliste nicht geschrieben – denselben Befehl erneut ausführen."
    sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update"
    case "$alt" in "$neuken"|*.*) ;; *) sky_cert_remove "$alt.$host" ;; esac
    ok "Konto heißt jetzt @$handle"
    echo "  Anmeldung ab jetzt mit dem NEUEN Handle (@$handle) – Apps und Programme, die den alten nutzen, dort anpassen."
}
sky_takedown() {   # sky_takedown KENNUNG true|false – SKY_DID ist gesetzt
    local ref=''
    [ "$2" = true ] && ref=',"ref":"ghostnode"'
    sky_api POST com.atproto.admin.updateSubjectStatus admin < <(printf '{"subject":{"$type":"com.atproto.admin.defs#repoRef","did":"%s"},"takedown":{"applied":%s%s}}' "$SKY_DID" "$2" "$ref")
    [ "$SKY_CODE" = 200 ] || return 1
    if [ "$2" = true ]; then sky_konto_set "$1" "$SKY_DID" gesperrt; else sky_konto_set "$1" "$SKY_DID" ok; fi
}
# Alles löschen, womit sich jemand weiter anmelden kann (Tabellen und Spalte „did“ aus @atproto/pds 0.7.1, account-manager/db/schema):
# App-Passwörter, Anmeldeseiten-Geräte, verbundene Apps, offene OAuth-Anfragen, OAuth- und Sitzungs-Token, E-Mail-Codes.
# Fehlt eine Tabelle (neue Version): nichts ändern und abbrechen. Die DID ist immer Parameter, nie Teil des SQL-Textes.
sky_revoke_db() {   # nur bei angehaltenem Dienst, als Dienst-Benutzer
    sky_as python3 -I -c 'import sqlite3, sys
db, did = sys.argv[1], sys.argv[2]
tables = ("app_password", "account_device", "authorized_client", "authorization_request", "token", "refresh_token", "email_token")
c = sqlite3.connect("file:" + db + "?mode=rw", uri=True, timeout=20, isolation_level=None)
for t in tables:
    if "did" not in [r[1] for r in c.execute("select * from pragma_table_info(?)", (t,))]:
        sys.exit("Tabelle %s fehlt oder hat keine Spalte did" % t)
c.execute("begin immediate")
for t in tables:
    c.execute("delete from " + t + " where did = ?", (did,))
c.execute("commit")' "$SKY_DATA/account.sqlite" "$SKY_DID"
}
sky_rotate_jwt() {   # neuer Sitzungsschlüssel in sky.env; alle anderen Zeilen (Verwaltungs-Passwort, PLC-Schlüssel) bleiben byte-gleich
    local alt neu pw plc inhalt
    alt=$(sky_env_val PDS_JWT_SECRET); pw=$(sky_env_val PDS_ADMIN_PASSWORD); plc=$(sky_env_val PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX)
    [ -n "$pw" ] && [ -n "$plc" ] && [ "$(grep -c '^PDS_JWT_SECRET=' "$SKY_ENV")" = 1 ] || return 1
    neu=$(openssl rand -hex 32 2>/dev/null || true)
    [[ "$neu" =~ ^[0-9a-f]{64}$ ]] && [ "$neu" != "$alt" ] || return 1
    inhalt=$(GN_SKY_JWT=$neu awk 'index($0, "PDS_JWT_SECRET=") == 1 { printf "PDS_JWT_SECRET=\047%s\047\n", ENVIRON["GN_SKY_JWT"]; next } { print }' "$SKY_ENV") || return 1
    [ "$(grep -v '^PDS_JWT_SECRET=' <<<"$inhalt")" = "$(grep -v '^PDS_JWT_SECRET=' "$SKY_ENV")" ] || return 1
    printf '%s\n' "$inhalt" | sky_write "$SKY_ENV" 0600 root:root || return 1
    [ "$(sky_env_val PDS_JWT_SECRET)" = "$neu" ] && [ "$(sky_env_val PDS_ADMIN_PASSWORD)" = "$pw" ] && [ "$(sky_env_val PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX)" = "$plc" ]
}
sky_weiter() { sky_dc up -d --force-recreate --remove-orphans >/dev/null 2>&1 || true; }   # neu erzeugen: nur so liest der Container den neuen Schlüssel
sky_revoke() {   # Dienst anhalten, abmelden, Sitzungsschlüssel erneuern, Dienst starten → 0 nur, wenn alles geklappt hat
    local rc=0 vorher
    [[ "$SKY_DID" =~ ^did:(plc:[a-z2-7]{24}|web:[a-z0-9.-]+)$ ]] || return 1
    vorher=$(trap -p INT TERM HUP)
    trap 'sky_weiter; warn "Abgebrochen – der Dienst läuft wieder, das Konto bleibt GESPERRT."; exit 130' INT TERM HUP   # nie mit angehaltenem Dienst enden
    if sky_dc stop >/dev/null 2>&1; then
        sky_revoke_db && sky_rotate_jwt || rc=1
        sky_weiter
        sky_wait || { warn "GhostSky läuft nach dem Abmelden nicht wieder – ghostnode sky update"; rc=1; }
    else rc=1; sky_weiter; fi
    trap - INT TERM HUP; eval "$vorher"
    return $rc
}
sky_new_password() {   # sky_new_password KENNUNG [1=nicht anzeigen] – neues Passwort, einmal ans Terminal (bzw. verworfen)
    local pw
    pw=$(rand 20)
    sky_api POST com.atproto.admin.updateAccountPassword admin < <(printf '{"did":"%s","password":"%s"}' "$SKY_DID" "$pw")
    [ "$SKY_CODE" = 200 ] || return 1
    [ "${2:-0}" = 1 ] || sky_show_password "$(sky_handle "$1")" "$pw"
}
SKY_NACHLAUF="An andere Dienste ausgestellte Tokens laufen spätestens nach 1 Stunde ab."
sky_hinweis_uebernahme() { warn "Falls das Konto übernommen war, reicht Entsperren nicht (Passwort und E-Mail sind unverändert): ghostnode sky konto abmelden $1 --email=ADRESSE"; }
sky_konto_zugang() {   # sky_konto_zugang abmelden|passwort|entsperren KENNUNG
    local art=$1 name=$2 mail='' nur=0 ohne=0 per=0 ziel='' a war=$SKY_STATUS bleibt
    for a in "${ARGS[@]}"; do
        case "$a" in --email=*) mail=${a#--email=} ;; --nur-passwort) nur=1 ;; --ohne-abmelden) ohne=1 ;; --per-mail) per=1 ;; esac
    done
    if [ "$per" = 1 ]; then   # Weg ohne Terminal: nur „passwort“ und „abmelden“, nur freie Konten mit echter Adresse
        [ "$art" != entsperren ] && [ -z "$mail" ] && [ "$nur" = 0 ] && [ "$ohne" = 0 ] || die "--per-mail gibt es nur bei „konto passwort“ und „konto abmelden“, ohne weitere Optionen."
        [ "$war" != gesperrt ] || die "Das Konto ist gesperrt – zuerst entsperren. Nichts geändert."
        sky_need_mail
        sky_konto_email || die "Für dieses Konto ist keine echte E-Mail-Adresse hinterlegt bzw. sie ist nicht lesbar$([ "$SKY_CODE" = 200 ] || printf ' (%s)' "$(sky_fehler)") – nichts geändert. Im Terminal: ghostnode sky konto abmelden $name --email=ADRESSE"
        ziel=$SKY_EMAIL; SKY_EMAIL=''
        warn "Die Mail geht an die Adresse, die jetzt beim Konto hinterlegt ist. Verdacht auf Übernahme? Nur sperren (ghostnode sky konto sperren $name), dann in der Konsole: ghostnode sky konto abmelden $name --email=ADRESSE"
        if [ "$art" = passwort ]; then   # nur die Mail: Passwort und Anmeldungen bleiben, bis die Person selbst ein neues setzt
            sky_reset_mail "$ziel" || die "Am Konto wurde nichts geändert; $(sky_mail_ausgang)."
            ok "Mail zum Zurücksetzen des Passworts verschickt ($(sky_handle "$name"))"; return 0
        fi
    fi
    [ -z "$mail" ] || [ "$art" = abmelden ] || die "--email= gibt es nur bei „konto abmelden“."
    [ -z "$mail" ] || sky_mail_ok "$mail" || die "Ungültige E-Mail-Adresse – nichts geändert."
    [ "$art" = entsperren ] || [ "$per" = 1 ] || sky_need_tty
    if [ "$art" = passwort ] && [ "$nur" = 1 ]; then
        sky_new_password "$name" || die "Passwort nicht geändert ($(sky_fehler))."
        ok "Neues Passwort gesetzt. App-Passwörter und verbundene Apps bleiben (--nur-passwort)."; return 0
    fi
    if [ "$art" = entsperren ] && [ "$ohne" = 1 ]; then
        sky_takedown "$name" false || die "Nicht geändert ($(sky_fehler))."
        ok "$(sky_handle "$name") entsperrt (ohne Abmelden)"; sky_hinweis_uebernahme "$name"; sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update"; return 0
    fi
    warn "Der Sitzungsschlüssel des Servers wird erneuert, der Dienst startet kurz neu: ALLE Konten müssen sich neu anmelden."
    bleibt="$(sky_handle "$name") bleibt GESPERRT. Erneut: ghostnode sky konto $art $name"
    [ "$per" = 0 ] || bleibt="$(sky_handle "$name") bleibt GESPERRT. In der Zentrale entsperren und sofort erneut „Alle Sitzungen beenden“; bei Übernahme nur in der Konsole: ghostnode sky konto abmelden $name --email=ADRESSE"
    sky_takedown "$name" true || die "Sperren nicht möglich ($(sky_fehler)) – nichts geändert."
    sky_revoke || die "Abmelden nicht möglich – $bleibt"
    if [ "$art" != entsperren ]; then
        sky_new_password "$name" "$per" || die "Passwort nicht geändert ($(sky_fehler)) – $bleibt"
    fi
    if [ -n "$mail" ]; then
        sky_api POST com.atproto.admin.updateAccountEmail admin < <(printf '{"account":"%s","email":"%s"}' "$SKY_DID" "$mail")
        mail=''
        [ "$SKY_CODE" = 200 ] || die "E-Mail nicht geändert ($(sky_fehler)) – $bleibt"
    fi
    if [ "$art" = passwort ] && [ "$war" = gesperrt ]; then ok "Alle Anmeldungen beendet, Konto war gesperrt und bleibt es."
    else
        sky_takedown "$name" false || die "Entsperren nicht möglich ($(sky_fehler)) – $bleibt"
        ok "$(sky_handle "$name"): alle Anmeldungen, App-Passwörter und verbundenen Apps beendet, Konto ist frei"
    fi
    if [ "$per" = 1 ]; then
        sky_reset_mail "$ziel" || { ziel=''; die "Abgemeldet und Passwort neu gesetzt; $(sky_mail_ausgang). Sonst in der Zentrale „Passwort per Mail“ wählen."; }
        ziel=''
        ok "Mail zum Setzen eines neuen Passworts verschickt"
    fi
    warn "$SKY_NACHLAUF"
    [ "$art" != entsperren ] || sky_hinweis_uebernahme "$name"
    [ "$art" != abmelden ] || echo "  Bitte prüfen: Handle, Profil und Beiträge; bei Verdacht auf einen Eingriff ins Namensverzeichnis: https://plc.directory/$SKY_DID/log"
    sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update"
}
sky_konto() {   # ghostnode sky konto anlegen|liste|name|passwort|abmelden|sperren|entsperren|loeschen [NAME]
    local sub=${1:-liste} name='' ans='' a ja=0
    local use="Aufruf: ghostnode sky konto anlegen NAME [--reserviert] [--email-stdin] [--per-mail] | liste | name KENNUNG NEUER-HANDLE [--ja] | passwort NAME [--nur-passwort|--per-mail] | abmelden NAME [--email=ADRESSE|--per-mail] | sperren NAME | entsperren NAME [--ohne-abmelden] | loeschen NAME [--ja]"
    case "$sub" in
        anlegen|neu) sky_konto_anlegen "${2:-}"; return ;;
        liste|list) sky_konto_liste; return ;;
        name|handle) sky_need_running; sky_konto_handle "${2:-}" "${3:-}"; return ;;
        passwort|abmelden|sperren|entsperren|loeschen|löschen) ;;
        *) die "$use" ;;
    esac
    [ -n "${2:-}" ] || die "$use"
    sky_need_running
    name=$(sky_kennung "$2") || exit 1
    sky_konto_did "$name"
    case "$sub" in
        passwort|abmelden|entsperren) sky_konto_zugang "$sub" "$name" ;;
        sperren)
            sky_takedown "$name" true || die "Nicht geändert ($(sky_fehler))."
            ok "$(sky_handle "$name") gesperrt (keine Anmeldung, Beiträge hier nicht mehr abrufbar)"; warn "Laufende Zugänge können noch bis zu 2 Stunden lesen und Direktnachrichten senden. Sofort beenden und gesperrt lassen: ghostnode sky konto passwort $name (abmelden würde wieder entsperren)."
            sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update" ;;
        loeschen|löschen)
            for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
            echo "  Löscht $(sky_handle "$name") endgültig: alle Beiträge, Bilder, Follower-Listen und die Anmeldung auf diesem Server."
            echo "  Der Name wird nicht neu vergeben. Der Eintrag im Namensverzeichnis (PLC) und Kopien bei anderen Stellen des Netzwerks bleiben möglich."
            if [ "$ja" != 1 ]; then
                [ -t 0 ] || die "Bitte im Terminal bestätigen oder „--ja“."
                read -r -p "  Zum Bestätigen den Namen eingeben ($name): " ans; [ "$ans" = "$name" ] || die "Abgebrochen – nichts gelöscht."
            fi
            sky_api POST com.atproto.admin.deleteAccount admin < <(printf '{"did":"%s"}' "$SKY_DID")
            [ "$SKY_CODE" = 200 ] || die "Nicht gelöscht ($(sky_fehler))."
            sky_konto_set "$name" "$SKY_DID" geloescht
            sky_nginx an || warn "nginx nicht aktualisiert – ghostnode sky update"
            case "$name" in *.*) ;; *) sky_cert_remove "$name.$(sky_host)" ;; esac
            ok "Konto gelöscht" ;;
    esac
}

# ---- Zustand, Prüfung, an/aus, entfernen
sky_status() {
    local host r r2
    step "🌤 GhostSky"
    sky_installed || { warn "nicht eingerichtet – ghostnode sky install"; return 0; }
    host=$(sky_host); r=$(sky_env_val PDS_CRAWLERS)
    ok "Adresse: $host · PDS $SKY_VERSION"
    if sky_off; then warn "abgeschaltet – ghostnode sky an"; return 0; fi
    is_active "$SKY_UNIT" && ok "Dienst aktiv" || warn "Dienst nicht aktiv – ghostnode sky update"
    sky_health && ok "antwortet auf 127.0.0.1:$SKY_PORT" || warn "antwortet nicht – docker compose -p $SKY_PROJECT -f $(sky_compose) logs"
    sky_has_cert "$host" && ok "Zertifikat vorhanden" || warn "kein Zertifikat für $host – ghostnode sky update"
    [ -f "$SKY_NGINX_DIR/sites-enabled/$SKY_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode sky update"
    if sky_offen; then warn "Versionswechsel offen (von außen 503) – ghostnode sky update"; fi
    [ ! -f "$SKY_DIR/fehlversion" ] || warn "Eine neue Version ist nicht gestartet und wird übersprungen – neuer Versuch: ghostnode sky update --erneut"
    for r2 in "$SKY_DATA"-defekt-*; do
        [ ! -d "$r2" ] || warn "Ersetzter Stand mit Kontodaten: $r2 – prüfen und dann löschen."
    done
    echo "  Konten: $(sky_konto_alle | wc -l | tr -d ' ') · Relay: ${r:-keines} · AppView: $(sky_env_val PDS_BSKY_APP_VIEW_URL)"
    echo "  Mailversand: $([ -n "$(sky_env_val PDS_EMAIL_SMTP_URL)" ] && echo an || echo aus)"
}
sky_code() { curl -s -o /dev/null -m 8 -w '%{http_code}' "$@" 2>/dev/null || true; }
sky_check() {   # Sicherheits-Selbsttest (nur lesen; die Sperren antwortet nginx selbst)
    sky_installed || return 0
    sky_off && return 0
    local host; host=$(sky_host)
    if sky_offen; then fail "GhostSky: Versionswechsel offen – ghostnode sky update"; return 0; fi
    [ "$(cat "$SKY_DIR/fehlversion" 2>/dev/null)" != "$(sky_image)" ] || fail "GhostSky: Version $SKY_VERSION ist nicht gestartet und wird übersprungen (auch Sicherheitsupdates) – neuer Versuch: ghostnode sky update --erneut"
    sky_health && ok "GhostSky: antwortet" || { fail "GhostSky: antwortet nicht – ghostnode sky status"; return 0; }
    sky_has_cert "$host" || return 0
    local p offen=''
    for p in com.atproto.server.createAccount com.atproto.server.reserveKemKey internal.pds.recountSpacesMigration; do
        [ "$(sky_code --resolve "$host:443:127.0.0.1" -X POST "https://$host/xrpc/$p")" = 403 ] || offen="$offen $p"
    done
    [ "$(sky_code --resolve "$host:443:127.0.0.1" -X POST "https://$host/@atproto/oauth-provider/~api/sign-up")" = 403 ] || offen="$offen sign-up"
    [ -z "$offen" ] && ok "GhostSky: Kontoanlage und Interna von außen gesperrt" || fail "GhostSky: von außen NICHT gesperrt:$offen – ghostnode sky update"
    [ "$(sky_code --resolve "$host:443:127.0.0.1" "https://$host/xrpc/com.atproto.admin.getAccountInfos")" = 403 ] \
        && ok "GhostSky: Verwaltung von außen gesperrt" || fail "GhostSky: Verwaltung von außen erreichbar – ghostnode sky update"
}
sky_aus() {
    sky_installed || die "GhostSky ist nicht eingerichtet."
    step "🌤 GhostSky abschalten"
    : > "$SKY_DIR/aus"
    systemctl disable --now "$SKY_UNIT" >/dev/null 2>&1 || true
    sky_dc down >/dev/null 2>&1 || warn "Container nicht sauber gestoppt – docker ps prüfen."
    sky_nginx aus || warn "nginx nicht aktualisiert."
    ok "abgeschaltet (nur 503) – Daten und Konten bleiben. Wieder ein: ghostnode sky an"
}
sky_remove() {   # Dienst, nginx weg; Daten + Schlüssel + Kontenliste (und damit der Backup-Haken) bleiben, außer mit --daten-loeschen
    local a ja=0 daten=0 ans='' host n anzahl
    local names=()
    sky_installed || [ -f "$SKY_ENV" ] || [ -d "$SKY_DATA" ] || die "GhostSky ist nicht eingerichtet."
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; [ "$a" = --daten-loeschen ] && daten=1; done
    host=$(sky_host)
    while IFS= read -r n; do [ -n "$n" ] && names+=("$n"); done < <(sky_konto_names)
    anzahl=$(sky_konto_alle | wc -l | tr -d ' ')
    echo "  GhostSky ($host) entfernen: die Konten ($anzahl) sind danach nicht mehr erreichbar."
    if [ "$daten" = 1 ]; then
        echo "  MIT --daten-loeschen gehen ENDGÜLTIG verloren: alle Beiträge, Bilder, Kontoschlüssel, der PLC-Rotationsschlüssel und die Kontenliste."
        echo "  Die Kennungen (PLC) bleiben im Netzwerk stehen und lassen sich dann mit den Schlüsseln dieses Servers nie wieder ändern oder umziehen."
        echo "  Besser vorher: Konten umziehen lassen oder einzeln löschen, und „ghostnode backup“."
    else echo "  Daten ($SKY_DATA), Schlüssel und Kontenliste bleiben – „ghostnode sky install“ stellt den Dienst wieder her."; fi
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „--ja“."
        if [ "$daten" = 1 ]; then read -r -p "  Wirklich alles löschen? Gib LOESCHEN ein: " ans; [ "$ans" = LOESCHEN ] || die "Abgebrochen – nichts geändert."
        else read -r -p "  Entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."; fi
    fi
    step "🌤 GhostSky entfernen"
    systemctl disable --now "$SKY_UNIT" >/dev/null 2>&1 || true
    [ ! -f "$(sky_compose)" ] || sky_dc down --remove-orphans >/dev/null 2>&1 || warn "Container nicht sauber gestoppt – docker ps prüfen."
    rm -f "${SKY_UNIT_DIR:?}/${SKY_UNIT:?}.service" "${SKY_DIR:?}/docker-compose.yml" "${SKY_DIR:?}/aus" "${SKY_DIR:?}/fehlversion" "${SKY_PUBLIC:?}"
    rmdir "$SKY_DIR" 2>/dev/null || true
    systemctl daemon-reload 2>/dev/null || true
    rm -f "${SKY_NGINX_DIR:?}/sites-enabled/${SKY_NAME:?}.conf" "${SKY_NGINX_DIR:?}/sites-available/${SKY_NAME:?}.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    for n in "${names[@]}"; do sky_cert_remove "$n.$host"; done
    sky_cert_remove "$host"
    if [ "$daten" = 1 ]; then
        rm -f "${SKY_HOOK:?}" "${SKY_ENV:?}" "${SKY_KONTEN:?}"
        if [ "$(basename "$SKY_DATA")" = ghostnode-sky ]; then
            rm -rf "${SKY_DATA:?}" "${SKY_VORHER:?}" "${SKY_VORHER:?}.alt" "${SKY_DATA:?}-defekt-"* "${SKY_DATA:?}-neu-"*
        fi
        ok "GhostSky samt Daten entfernt."
    else ok "GhostSky entfernt – Daten liegen weiter unter $SKY_DATA und bleiben im täglichen Backup."; fi
}
cmd_sky() {   # ghostnode sky …
    local pos=() a use="Aufruf: ghostnode sky [status|install|update|check|an|aus|konto anlegen|liste|name|passwort|abmelden|sperren|entsperren|loeschen NAME|remove [--ja] [--daten-loeschen]]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --relay=*|--appview=*|--appview-did=*|--ja|--daten-loeschen|--email-stdin|--reserviert|--erneut|--email=*|--nur-passwort|--ohne-abmelden|--per-mail|--email-auftrag=*) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) sky_status ;;
        install) sky_install || exit 1 ;;
        update) sky_installed || die "GhostSky ist nicht eingerichtet – zuerst: ghostnode sky install"; sky_install || exit 1 ;;
        check) sky_installed || die "GhostSky ist nicht eingerichtet."; sky_check; [ "$FAILS" = 0 ] || exit 1 ;;
        an) sky_installed || die "GhostSky ist nicht eingerichtet – zuerst: ghostnode sky install"; SKY_AN=1; sky_install || exit 1 ;;
        aus) sky_aus ;;
        konto|konten) sky_konto "${pos[1]:-liste}" "${pos[2]:-}" "${pos[3]:-}" ;;
        remove|entfernen) sky_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-sky
