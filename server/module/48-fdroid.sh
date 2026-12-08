# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-fdroid: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-fdroid (9.6: eigene F-Droid-Paketquelle https://<domain>/fdroid/repo – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/fdroid_root_test.sh)
# Werkzeug: fdroidserver aus den Debian/Ubuntu-Paketen (AGPL-3.0-or-later, eigenständiges Programm; das Script ruft nur „fdroid update“ auf).
# Signiert wird NUR auf diesem Server: Schlüsselbund /etc/ghostnode/fdroid/keystore.p12 (0600 root), Passwort zufällig in
# /etc/ghostnode/fdroid/secrets.env (0600 root) – nie auf dem Bildschirm, nie in der Prozessliste (keytool/fdroid lesen es aus der Umgebung).
# Apps: die Android-APKs der GitHub-Releases von ghostnode-labs/vrc_nexus (feste Namensmuster), Größe + SHA-256 geprüft, mit .sig
# (Ed25519, Format wie backend/updsig.js der App) auch die Signatur. Die letzten 3 Versionen je App bleiben. Veröffentlicht wird
# atomar (Kopie + Umbenennen eines Links) nach $WEB_DIR/fdroid/repo – root-eigen, nur statische Dateien, PHP dort nie ausführbar.
# Ideen (nicht Code) aus der Doku „Setup an F-Droid App Repo“ (f-droid.org/docs) und fdroidserver/examples/config.yml.
FD_DIR=${FD_DIR:-$CONF_DIR/fdroid}
FD_KEYSTORE=${FD_KEYSTORE:-$FD_DIR/keystore.p12}
FD_SECRETS=${FD_SECRETS:-$FD_DIR/secrets.env}
FD_WORK=${FD_WORK:-/var/lib/ghostnode-fdroid}
FD_CRON_FILE=${FD_CRON_FILE:-/etc/cron.d/ghostnode-fdroid}
FD_APACHE=${FD_APACHE:-/etc/apache2/ghostnode-fdroid.conf}
FD_VHOST=${FD_VHOST:-/etc/apache2/sites-available/ghostnode.conf}
FD_ALIAS=ghostnode-repo
FD_KEEP=${FD_KEEP:-3}                      # Versionen je App
FD_MAX_MB=${FD_MAX_MB:-400}                # größte erlaubte APK
FD_MIN_TOOL=2.2                            # fdroidserver ≥ 2.2: index-v2 (aktuelle F-Droid-Apps) und Anti-Feature „NSFW“ (Debian 12, Ubuntu 24.04)
FD_SRC_REPO=ghostnode-labs/vrc_nexus
FD_API_URL=${FD_API_URL:-https://api.github.com/repos/$FD_SRC_REPO/releases?per_page=30}
# öffentlicher Update-Schlüssel der Apps (= UPDATE_PUBKEY in apps/vrc-nexus/backend/updsig.js, Ed25519/SPKI Base64)
FD_UPD_PUBKEY=${FD_UPD_PUBKEY:-MCowBQYDK2VwAyEAZz6/mQzDyA8cGmgXO0PpdjxWTB4nDPNaZhIj3gUsu9A=}
# Dateiname → App-ID (aus capacitor.config.json bzw. den build.gradle-Dateien im App-Repo); nur diese Namen werden je geladen
FD_APPS=(
    '^VRC-Nexus-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})-android\.apk$ de.ghostnode.vrcnexus'
    '^VRC-Nexus-Watch-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})-wearos\.apk$ dev.ghostnode.nexuswatch'
    '^VRC-Nexus-WatchFace-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})-wearos\.apk$ dev.ghostnode.nexuswatch.face'
    '^Nexus-Pet-([0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6})\.apk$ dev.ghostnode.nexuspet'
)
fd_web_dir() { echo "$WEB_DIR/fdroid"; }
fd_enabled() { [ -s "$FD_KEYSTORE" ] && [ -s "$FD_SECRETS" ]; }
fd_ver_ok() { [ -n "$1" ] && [ "$(printf '%s\n%s\n' "$FD_MIN_TOOL" "$1" | sort -V | head -1)" = "$FD_MIN_TOOL" ]; }
fd_tools() {   # fdroidserver + keytool/openssl/rsync/curl/python3; Version prüfen → FD_TOOL_VERSION
    command -v fdroid >/dev/null || install_quiet fdroidserver || { warn "Paket „fdroidserver“ ließ sich nicht installieren."; return 1; }
    command -v keytool >/dev/null || install_quiet default-jre-headless || { warn "keytool fehlt (Paket default-jre-headless)."; return 1; }
    local c; for c in openssl rsync curl python3; do command -v "$c" >/dev/null || install_quiet "$c" || { warn "$c fehlt."; return 1; }; done
    FD_TOOL_VERSION=$(fdroid --version 2>/dev/null | grep -oE '[0-9]+(\.[0-9]+)+' | head -1)
    fd_ver_ok "$FD_TOOL_VERSION" || { warn "fdroidserver ${FD_TOOL_VERSION:-?} ist zu alt – nötig ist mindestens $FD_MIN_TOOL (index-v2, Anti-Feature NSFW): Debian 12/13 oder Ubuntu 24.04."; return 1; }
}
fd_env() { conf_source_ok "$FD_SECRETS" || return 1; set -a; # shellcheck source=/dev/null
    . "$FD_SECRETS"; set +a; }   # nur in Subshells aufrufen: FD_KS_PASS liegt dann in der Umgebung, nie auf argv
fd_fingerprint() {   # SHA-256 des Signier-Zertifikats (DER), klein geschrieben – das ist der F-Droid-Fingerabdruck der Paketquelle
    local fp
    fp=$( ( fd_env; keytool -exportcert -rfc -keystore "$FD_KEYSTORE" -storetype PKCS12 -alias "$FD_ALIAS" -storepass:env FD_KS_PASS 2>/dev/null ) \
        | openssl x509 -outform DER 2>/dev/null | openssl dgst -sha256 -r 2>/dev/null | awk '{print tolower($1)}')
    [[ "$fp" =~ ^[0-9a-f]{64}$ ]] || return 1
    echo "$fp"
}
fd_init() {   # „init“: Schlüsselbund einmalig anlegen (nie überschreiben – sonst müssten alle die Quelle neu hinzufügen), Fingerabdruck zeigen
    local fp
    fd_tools || return 1
    install -d -m 0700 "$FD_DIR"; chown root:root "$FD_DIR" 2>/dev/null || true; chmod 700 "$FD_DIR"
    if [ -s "$FD_KEYSTORE" ] && [ ! -s "$FD_SECRETS" ]; then die "Schlüsselbund $FD_KEYSTORE ohne Passwort-Datei – nichts überschrieben (Backup: /etc/ghostnode im Server-Backup)."; fi
    if [ ! -s "$FD_KEYSTORE" ]; then
        ( umask 077; printf "FD_KS_PASS='%s'\n" "$(rand 48)" > "$FD_SECRETS.tmp" ) && mv -f "$FD_SECRETS.tmp" "$FD_SECRETS"
        chown root:root "$FD_SECRETS" 2>/dev/null || true; chmod 600 "$FD_SECRETS"
        rm -f "$FD_KEYSTORE.tmp"
        ( umask 077; fd_env; keytool -genkeypair -noprompt -keystore "$FD_KEYSTORE.tmp" -storetype PKCS12 -alias "$FD_ALIAS" -keyalg RSA -keysize 4096 \
            -sigalg SHA256withRSA -validity 10000 -dname "CN=GhostNode F-Droid Repo, O=GhostNode Labs" -storepass:env FD_KS_PASS -keypass:env FD_KS_PASS ) </dev/null >/dev/null 2>&1 \
            && [ -s "$FD_KEYSTORE.tmp" ] || { rm -f "$FD_KEYSTORE.tmp"; die "Schlüsselbund ließ sich nicht anlegen (keytool)."; }
        mv -f "$FD_KEYSTORE.tmp" "$FD_KEYSTORE"
        ok "Signier-Schlüssel angelegt: $FD_KEYSTORE (nur root)"
    else ok "Signier-Schlüssel vorhanden: $FD_KEYSTORE (bleibt – der Fingerabdruck ändert sich nie)"; fi
    chown root:root "$FD_KEYSTORE" 2>/dev/null || true; chmod 600 "$FD_KEYSTORE" "$FD_SECRETS"
    fp=$(fd_fingerprint) || die "Fingerabdruck ließ sich nicht lesen (keytool/openssl)."
    echo
    echo "  Fingerabdruck der Paketquelle (SHA-256):  $fp"
    echo "  Adresse für F-Droid:  https://${DOMAIN:-<domain>}/fdroid/repo?fingerprint=${fp^^}"
    echo "  Weiter: ghostnode fdroid update   (danach täglich automatisch; QR-Code auf https://${DOMAIN:-<domain>}/fdroid.php)"
}
fd_config_write() {   # config.yml (0600) – Passwörter nur als Verweis auf die Umgebung
    [[ "${DOMAIN:-}" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || { warn "F-Droid: Domain fehlt/ungültig."; return 1; }
    ( umask 077; cat > "$FD_WORK/config.yml.tmp" <<EOF
# erzeugt von ghostnode-root.sh (ghostnode fdroid) – nicht von Hand ändern
repo_url: https://$DOMAIN/fdroid/repo
repo_name: GhostNode
repo_icon: ghostnode.png
repo_description: >-
  GhostNode-Apps (VRC Nexus, Nexus Watch, Zifferblatt, Nexus Pet) direkt vom GhostNode-Server – signiert, Updates automatisch.
  GhostNode apps (VRC Nexus, Nexus Watch, watch face, Nexus Pet) straight from the GhostNode server – signed, updated automatically.
archive_older: 0
keystore: $FD_KEYSTORE
repo_keyalias: $FD_ALIAS
keystorepass: {env: FD_KS_PASS}
keypass: {env: FD_KS_PASS}
keydname: CN=GhostNode F-Droid Repo, O=GhostNode Labs
EOF
    ) && chmod 600 "$FD_WORK/config.yml.tmp" && mv -f "$FD_WORK/config.yml.tmp" "$FD_WORK/config.yml"
    local ic; for ic in "${WEB_DIR:-}/assets/img/pwa-512.png" "$(cd "$(dirname "$(readlink -f "$0")")/.." 2>/dev/null && pwd)/assets/img/pwa-512.png"; do   # Webseite, sonst Checkout des Scripts
        if [ -f "$ic" ]; then install -d -m 0755 "$FD_WORK/repo/icons"; install -m 0644 "$ic" "$FD_WORK/repo/icons/ghostnode.png"; break; fi
    done
}
fd_yq() { local v=${1//\\/\\\\}; v=${v//\"/\\\"}; printf '"%s"' "$v"; }   # YAML-Text in doppelten Anführungszeichen
fd_meta() {   # fd_meta ID NAME "KATEGORIEN" "ANTI-FEATURES" SUMMARY_DE SUMMARY_EN DESC_DE DESC_EN
    local id=$1 name=$2 cats=$3 af=$4 c l d=$FD_WORK/metadata
    install -d -m 0755 "$d/$id/de-DE" "$d/$id/en-US"
    {   echo "# erzeugt von ghostnode-root.sh (ghostnode fdroid)"
        echo "Categories:"; for c in $cats; do echo "  - ${c//_/ }"; done
        echo "License: AGPL-3.0-only"
        echo "AuthorName: GhostNode Labs"
        echo "WebSite: https://$DOMAIN/"
        echo "SourceCode: https://github.com/$FD_SRC_REPO"
        echo "IssueTracker: https://github.com/$FD_SRC_REPO/issues"
        echo "Changelog: https://$DOMAIN/changelog.php"
        echo "Name: $(fd_yq "$name")"
        if [ -n "$af" ]; then echo "AntiFeatures:"; for c in $af; do echo "  - $c"; done; fi
        echo "Summary: $(fd_yq "$6")"   # in Anführungszeichen: „: “ im Text wäre sonst ein YAML-Fehler
        echo "Description: |-"; printf '%s\n' "$8" | sed 's/^\(.\)/  \1/'   # Leerzeilen ohne Leerzeichen (yamllint: trailing spaces)
    } > "$d/$id.yml"
    printf '%s\n' "$5" > "$d/$id/de-DE/summary.txt"; printf '%s\n' "$7" > "$d/$id/de-DE/description.txt"
    printf '%s\n' "$6" > "$d/$id/en-US/summary.txt"; printf '%s\n' "$8" > "$d/$id/en-US/description.txt"
    for l in de-DE en-US; do printf '%s\n' "$name" > "$d/$id/$l/name.txt"; done
}
fd_metadata_write() {   # Beschreibungen (Deutsch + Englisch). 🔞: nur „***“ – Details stehen ausschließlich in CHANGELOG-NSFW.md der App
    rm -rf "${FD_WORK:?}/metadata"; install -d -m 0755 "$FD_WORK/metadata"
    fd_meta de.ghostnode.vrcnexus "VRC Nexus" "Internet Multimedia" "NSFW NonFreeNet" \
        "Begleiter für VRChat: Freunde, Welten, Verlauf und mehr" \
        "Companion for VRChat: friends, worlds, history and more" \
        "$(printf '%s\n' "VRC Nexus von GhostNode Labs – die eigenständige Android-Version des VRChat-Begleiters (ohne PC-Funktionen)." "" \
            "* Freunde und Orte, Verlauf und Statistiken" "* Welten, Avatare und Gruppen" "* Daten bleiben lokal auf dem Gerät" "" \
            "Die App nutzt die VRChat-API (ein nicht freier Netzdienst)." "🔞 *** nur nach Altersprüfung." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "VRC Nexus by GhostNode Labs – the standalone Android version of the VRChat companion (without PC features)." "" \
            "* Friends and locations, history and statistics" "* Worlds, avatars and groups" "* Data stays local on the device" "" \
            "The app uses the VRChat API (a non-free network service)." "🔞 *** only after age verification." "" "Source code: AGPL-3.0-only.")"
    fd_meta dev.ghostnode.nexuswatch "VRC Nexus Watch" "Sports_&_Health Connectivity" "NSFW" \
        "Wear-OS-App zu VRC Nexus: Puls, Panic, Schnellaktionen" \
        "Wear OS app for VRC Nexus: heart rate, panic, quick actions" \
        "$(printf '%s\n' "Die Uhr-App zu VRC Nexus (Wear OS 3 oder neuer): Puls messen, Panic-Taste, Schnellaktionen und Akkustände." "Verbindet sich im Heimnetz mit der VRC-Nexus-App auf dem PC." "🔞 *** nur, wenn am PC nach Altersprüfung freigeschaltet." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "The watch app for VRC Nexus (Wear OS 3 or newer): heart rate, panic button, quick actions and battery levels." "Connects to the VRC Nexus desktop app on your local network." "🔞 *** only when unlocked on the PC after age verification." "" "Source code: AGPL-3.0-only.")"
    fd_meta dev.ghostnode.nexuswatch.face "VRC Nexus Zifferblatt" "Theming Time" "" \
        "Zifferblatt „VRC Nexus“ für Wear OS" \
        "VRC Nexus watch face for Wear OS" \
        "$(printf '%s\n' "Das Zifferblatt „VRC Nexus“ im GhostNode-Look (Wear OS 4 oder neuer)." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "The “VRC Nexus” watch face in the GhostNode look (Wear OS 4 or newer)." "" "Source code: AGPL-3.0-only.")"
    fd_meta dev.ghostnode.nexuspet "Nexus Pet" "Games" "" \
        "Virtuelles Haustier: zieh deinen Geistling auf" \
        "Virtual pet: raise your own little ghost" \
        "$(printf '%s\n' "Nexus Pet: füttern, spielen, putzen – dein Geistling entwickelt sich in 13 Formen, mit Widget." "Funktioniert ohne Konto und ohne Internet." "" "Quelltext: AGPL-3.0-only.")" \
        "$(printf '%s\n' "Nexus Pet: feed, play, clean – your little ghost evolves into 13 forms, with a widget." "Works without an account and without internet." "" "Source code: AGPL-3.0-only.")"
}
fd_releases() {   # → Pfad einer Release-Liste: der Zwischenspeicher der Webseite (≤ 6 h), sonst die GitHub-API (eigener Zwischenspeicher 1 h)
    local site="$WEB_DIR/data/cache/releases_vrc.json" own="$FD_WORK/releases.json" now; now=$(date +%s)
    if [ -s "$site" ] && [ $(( now - $(stat -c %Y "$site") )) -lt 21600 ] && [ "$(stat -c %s "$site")" -lt 5242880 ]; then
        cp -f "$site" "$FD_WORK/releases-site.json" && { echo "$FD_WORK/releases-site.json"; return 0; }
    fi
    if [ -s "$own" ] && [ $(( now - $(stat -c %Y "$own") )) -lt 3600 ]; then echo "$own"; return 0; fi
    if curl --proto '=https' --proto-redir '=https' -fsSL --max-time 30 --max-filesize 5242880 -H 'Accept: application/vnd.github+json' -H 'User-Agent: GhostNode-FDroid' \
        -o "$own.tmp" "$FD_API_URL" 2>/dev/null && [ -s "$own.tmp" ]; then mv -f "$own.tmp" "$own"; echo "$own"; return 0; fi
    rm -f "$own.tmp"
    [ -s "$own" ] && { echo "$own"; return 0; }   # GitHub weg → alter Stand
    return 1
}
fd_plan() {   # fd_plan RELEASES.json → je APK eine Zeile (Tab): APP VERSION RELEASE NAME URL GRÖSSE SHA256|- SIG-URL|- SHA-URL|- SIG-PFLICHT LISTEN-URL|-
    local p a; p=""; for a in "${FD_APPS[@]}"; do p+="$a"$'\n'; done
    python3 -I - "$1" "$FD_KEEP" "$FD_SRC_REPO" "$p" <<'PY'
import json, re, sys
src, keep, slug, pats = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4]
APPS = [(re.compile(l.rsplit(' ', 1)[0]), l.rsplit(' ', 1)[1]) for l in pats.splitlines() if l.strip()]
VER = re.compile(r'\d{1,6}\.\d{1,6}\.\d{1,6}')
LISTRX = re.compile(r'[A-Za-z0-9][A-Za-z0-9._-]{0,180}-signaturen\.json')
TAG = re.compile(r'vrc-nexus-v(\d{1,6}\.\d{1,6}\.\d{1,6})')
URL = re.compile(r'https://github\.com/' + re.escape(slug) + r'/releases/download/[A-Za-z0-9._-]{1,80}/([A-Za-z0-9][A-Za-z0-9._-]{0,199})')
try:
    with open(src, 'rb') as f: data = json.loads(f.read(5242881).decode('utf-8'))
except Exception: sys.exit(1)
rels = []
for r in data if isinstance(data, list) else []:
    if not isinstance(r, dict): continue
    if 'tag_name' in r:   # GitHub-API
        m = TAG.fullmatch(str(r.get('tag_name', '')))
        if r.get('draft') or r.get('prerelease') or not m: continue
        rv, assets = m.group(1), []
        for a in r.get('assets') or []:
            if not isinstance(a, dict): continue
            dg = str(a.get('digest') or '')
            assets.append({'name': a.get('name'), 'url': a.get('browser_download_url'), 'size': a.get('size'), 'sha256': dg[7:] if dg.startswith('sha256:') else ''})
    elif 'v' in r and 'assets' in r:   # Zwischenspeicher der Webseite (rel_parse in inc/modules/releases.php)
        rv = str(r.get('v'))
        if r.get('pre') or not VER.fullmatch(rv) or not isinstance(r.get('assets'), list): continue
        assets = [a for a in r['assets'] if isinstance(a, dict)]
    else: continue
    rels.append((tuple(int(x) for x in rv.split('.')), rv, assets))
rels.sort(key=lambda x: x[0], reverse=True)
seen, count = set(), {}
for _, rv, assets in rels:
    by = {}
    for a in assets:
        n, u = str(a.get('name') or ''), str(a.get('url') or '')
        m = URL.fullmatch(u)
        if m and m.group(1) == n: by[n] = a
    def app_of(n):
        for rx, app in APPS:
            m = rx.fullmatch(n)
            if m: return app, m.group(1)
        return None
    apks = [n for n in by if app_of(n)]
    lists = sorted(n for n in by if LISTRX.fullmatch(n))   # Prüfliste „…-signaturen.json“ (Format v2) hat Vorrang vor den einzelnen .sig-Dateien
    list_url = by[lists[0]]['url'] if lists else '-'
    need_sig = list_url != '-' or any(n + '.sig' in by for n in apks)   # hat dieses Release signierte APKs, müssen alle APKs signiert sein
    for n in sorted(apks):
        app, ver = app_of(n)
        size = by[n].get('size')
        if n in seen or not isinstance(size, int) or size <= 0 or count.get(app, 0) >= keep: continue
        seen.add(n); count[app] = count.get(app, 0) + 1
        sha = str(by[n].get('sha256') or '').lower()
        print('\t'.join([app, ver, rv, n, by[n]['url'], str(size), sha if re.fullmatch(r'[0-9a-f]{64}', sha) else '-',
                         by[n + '.sig']['url'] if n + '.sig' in by else '-', by[n + '.sha256']['url'] if n + '.sha256' in by else '-', '1' if need_sig else '0', list_url]))
PY
}
fd_get() {   # fd_get URL ZIEL MAX_BYTES – nur https (auch nach Weiterleitungen)
    curl --proto '=https' --proto-redir '=https' -fsSL --max-time 900 --max-filesize "$3" -H 'User-Agent: GhostNode-FDroid' -o "$2" "$1" 2>/dev/null && [ -s "$2" ] \
        && [ "$(stat -c %s "$2")" -le "$3" ]
}
fd_sig_check() {   # fd_sig_check SIG-DATEI NAME GRÖSSE SHA256 VERSION… → 0 = gültige Ed25519-Signatur über
    #   ghostnode-update-v1 \n app \n version \n datei \n größe \n sha256   (wie backend/updsig.js der App, eigene Umsetzung mit openssl)
    local sig=$1 name=$2 size=$3 sha=$4 d rc; shift 4
    [[ "$FD_UPD_PUBKEY" =~ ^MCowBQYDK2VwAyEA[A-Za-z0-9+/]{43}=$ ]] || return 1
    d=$(mktemp -d "$FD_WORK/tmp/sig.XXXXXX") || return 1
    python3 -I - "$sig" "$name" "$size" "$sha" "$d" "$@" <<'PY' || { rm -rf "$d"; return 1; }
import base64, json, re, sys
f, name, size, sha, d = sys.argv[1:6]; vers = sys.argv[6:]
try:
    with open(f, 'rb') as fh: raw = fh.read(4097)
    s = json.loads(raw.decode('utf-8')) if len(raw) <= 4096 else None
except Exception: s = None
if not isinstance(s, dict) or s.get('v') != 1 or s.get('alg') != 'ed25519' or not isinstance(s.get('sig'), str): sys.exit(1)
app, ver = str(s.get('app', '')), str(s.get('version', ''))
if not re.fullmatch(r'[a-z0-9-]{1,40}', app) or not re.fullmatch(r'\d{1,6}\.\d{1,6}\.\d{1,6}', ver) or ver not in vers: sys.exit(1)
if str(s.get('file')) != name or not isinstance(s.get('size'), int) or str(s.get('size')) != size or str(s.get('sha256')) != sha: sys.exit(1)
try: sig = base64.b64decode(s['sig'], validate=True)
except Exception: sys.exit(1)
if len(sig) != 64: sys.exit(1)
with open(d + '/msg', 'wb') as fh: fh.write('\n'.join(['ghostnode-update-v1', app, ver, name, size, sha]).encode('utf-8'))
with open(d + '/sig', 'wb') as fh: fh.write(sig)
PY
    printf -- '-----BEGIN PUBLIC KEY-----\n%s\n-----END PUBLIC KEY-----\n' "$FD_UPD_PUBKEY" > "$d/pub.pem"
    openssl pkeyutl -verify -pubin -inkey "$d/pub.pem" -rawin -in "$d/msg" -sigfile "$d/sig" >/dev/null 2>&1; rc=$?
    rm -rf "$d"; return $rc
}
fd_list_load() {   # fd_list_load RELEASE LISTEN-URL → 0 = Prüfliste (Format v2, signaturen.json) geladen und Ed25519-Signatur gültig; je Release nur einmal geprüft
    #   Signierter Text: ghostnode-update-list-v2 \n app \n version \n signed_at \n Anzahl \n je Datei „Name<TAB>Größe<TAB>sha256“ (nach Name sortiert) – eigene Umsetzung mit openssl
    local rv=$1 url=$2 dir="$FD_WORK/tmp/lists" f d rc
    install -d -m 0700 "$dir"
    [ -s "$dir/$rv.tsv" ] && return 0
    [ -e "$dir/$rv.bad" ] && return 1
    [[ "$FD_UPD_PUBKEY" =~ ^MCowBQYDK2VwAyEA[A-Za-z0-9+/]{43}=$ ]] || { : > "$dir/$rv.bad"; return 1; }
    f="$dir/$rv.json"
    fd_get "$url" "$f" 65536 || { rm -f "$f"; : > "$dir/$rv.bad"; warn "F-Droid: Release $rv – Prüfliste nicht ladbar."; return 1; }
    d=$(mktemp -d "$FD_WORK/tmp/lst.XXXXXX") || return 1
    python3 -I - "$f" "$rv" "$d" <<'PY' || { rm -rf "$d" "$f"; : > "$dir/$rv.bad"; warn "F-Droid: Release $rv – Prüfliste ungültig (Form)."; return 1; }
import base64, json, re, sys
f, rv, d = sys.argv[1:4]
try:
    with open(f, 'rb') as fh: raw = fh.read(65537)
    s = json.loads(raw.decode('utf-8')) if len(raw) <= 65536 else None
except Exception: s = None
if not isinstance(s, dict) or s.get('v') != 2 or s.get('alg') != 'ed25519' or not isinstance(s.get('sig'), str) or not isinstance(s.get('files'), dict): sys.exit(1)
app, ver, at = s.get('app'), s.get('version'), s.get('signed_at')
if not all(isinstance(x, str) for x in (app, ver, at)): sys.exit(1)
if not re.fullmatch(r'[a-z0-9-]{1,40}', app) or ver != rv or not re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', at) or len(s['files']) > 500: sys.exit(1)
rows = []
for n, e in s['files'].items():
    if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{0,199}', n) or not isinstance(e, dict): sys.exit(1)
    z, h = e.get('size'), e.get('sha256')
    if type(z) is not int or z < 0 or not isinstance(h, str) or not re.fullmatch(r'[0-9a-f]{64}', h): sys.exit(1)
    rows.append((n.encode('utf-8'), n, z, h))
rows.sort()   # Bytereihenfolge
try: sig = base64.b64decode(s['sig'], validate=True)
except Exception: sys.exit(1)
if len(sig) != 64: sys.exit(1)
lines = ['ghostnode-update-list-v2', app, ver, at, str(len(rows))] + ['%s\t%d\t%s' % (n, z, h) for _, n, z, h in rows]
with open(d + '/msg', 'wb') as fh: fh.write('\n'.join(lines).encode('utf-8'))
with open(d + '/sig', 'wb') as fh: fh.write(sig)
with open(d + '/tsv', 'w') as fh: fh.write(''.join('%s\t%d\t%s\n' % (n, z, h) for _, n, z, h in rows))
PY
    printf -- '-----BEGIN PUBLIC KEY-----\n%s\n-----END PUBLIC KEY-----\n' "$FD_UPD_PUBKEY" > "$d/pub.pem"
    openssl pkeyutl -verify -pubin -inkey "$d/pub.pem" -rawin -in "$d/msg" -sigfile "$d/sig" >/dev/null 2>&1; rc=$?
    if [ "$rc" = 0 ] && [ -s "$d/tsv" ]; then mv -f "$d/tsv" "$dir/$rv.tsv"; else : > "$dir/$rv.bad"; warn "F-Droid: Release $rv – Prüfliste hat keine gültige Signatur, Release abgelehnt."; rc=1; fi
    rm -rf "$d" "$f"; return "$rc"
}
fd_list_has() {   # fd_list_has RELEASE NAME GRÖSSE SHA256 → 0 = steht genau so in der geprüften Liste
    awk -F'\t' -v n="$2" -v z="$3" -v h="$4" '$1 == n && $2 == z && $3 == h { f = 1 } END { exit !f }' "$FD_WORK/tmp/lists/$1.tsv"
}
fd_fetch() {   # fd_fetch APP VERSION RELEASE NAME URL GRÖSSE SHA SIG-URL SHA-URL PFLICHT LISTEN-URL → APK geprüft nach repo/ (0), abgelehnt (1)
    local app=$1 ver=$2 rv=$3 name=$4 url=$5 size=$6 sha=$7 sigurl=$8 shaurl=$9 need=${10} listurl=${11:--} tmp h want
    [ -s "$FD_WORK/repo/$name" ] && return 0   # schon geprüft und übernommen
    tmp="$FD_WORK/tmp/$name.part"; rm -f "$tmp" "$tmp".*
    if [ "$listurl" != - ]; then fd_list_load "$rv" "$listurl" || { warn "F-Droid: $name abgelehnt – Prüfliste des Releases ungültig."; return 1; }; fi   # schlechte Liste = Release abgelehnt, nichts wird geladen
    fd_get "$url" "$tmp" $(( FD_MAX_MB * 1048576 )) || { rm -f "$tmp"; warn "F-Droid: $name ließ sich nicht laden."; return 1; }
    [ "$(stat -c %s "$tmp")" = "$size" ] || { rm -f "$tmp"; warn "F-Droid: $name abgelehnt – Größe passt nicht zum Release."; return 1; }
    h=$(sha256sum "$tmp" | awk '{print $1}')
    if [ "$sha" != - ] && [ "$h" != "$sha" ]; then rm -f "$tmp"; warn "F-Droid: $name abgelehnt – SHA-256 passt nicht zu GitHub."; return 1; fi
    if [ "$shaurl" != - ]; then
        fd_get "$shaurl" "$tmp.sha256" 4096 || { rm -f "$tmp" "$tmp.sha256"; warn "F-Droid: $name abgelehnt – $name.sha256 nicht ladbar."; return 1; }
        want=$(grep -oE '\b[0-9a-fA-F]{64}\b' "$tmp.sha256" | head -1 | tr 'A-F' 'a-f'); rm -f "$tmp.sha256"
        [ -n "$want" ] && [ "$want" = "$h" ] || { rm -f "$tmp"; warn "F-Droid: $name abgelehnt – passt nicht zu $name.sha256."; return 1; }
    fi
    if [ "$listurl" != - ]; then
        fd_list_has "$rv" "$name" "$size" "$h" || { rm -f "$tmp"; warn "F-Droid: $name abgelehnt – steht nicht (mit Größe + SHA-256) in der signierten Prüfliste."; return 1; }
        sigurl=list   # nur für die Meldung unten
    elif [ "$sigurl" != - ]; then
        fd_get "$sigurl" "$tmp.sig" 4096 || { rm -f "$tmp" "$tmp.sig"; warn "F-Droid: $name abgelehnt – Signatur nicht ladbar."; return 1; }
        fd_sig_check "$tmp.sig" "$name" "$size" "$h" "$ver" "$rv" || { rm -f "$tmp" "$tmp.sig"; warn "F-Droid: $name abgelehnt – Signatur ungültig."; return 1; }
        rm -f "$tmp.sig"
    elif [ "$need" = 1 ]; then rm -f "$tmp"; warn "F-Droid: $name abgelehnt – unsigniert, obwohl das Release signierte APKs hat."; return 1; fi
    chmod 644 "$tmp"; mv -f "$tmp" "$FD_WORK/repo/$name"
    ok "F-Droid: $name übernommen ($app $ver$([ "$sigurl" != - ] && echo ', Signatur ✓'))"
}
fd_prune() {   # je App nur die neuesten $FD_KEEP Versionen; fremde Dateien (nicht nach Muster) fliegen raus
    local f n a rx keep_list=() cnt
    for a in "${FD_APPS[@]}"; do
        rx=${a% *}; cnt=0
        while IFS= read -r n; do
            [ -n "$n" ] || continue
            cnt=$((cnt + 1)); if [ "$cnt" -le "$FD_KEEP" ]; then keep_list+=("$n"); else rm -f "$FD_WORK/repo/$n"; fi
        done < <(for f in "$FD_WORK"/repo/*.apk; do [ -e "$f" ] || continue; n=${f##*/}; if [[ "$n" =~ $rx ]]; then printf '%s %s\n' "${BASH_REMATCH[1]}" "$n"; fi; done | sort -V -r -k1,1 | awk '{print $2}')
    done
    for f in "$FD_WORK"/repo/*.apk; do
        [ -e "$f" ] || continue; n=${f##*/}
        [[ " ${keep_list[*]} " == *" $n "* ]] || rm -f "$f"
    done
}
fd_htaccess() {   # nur statische Dateien: kein PHP/CGI, JSON erlaubt (die Webseite sperrt *.json sonst), richtige Typen
    cat <<'EOF'
# erzeugt von ghostnode-root.sh (ghostnode fdroid) – F-Droid-Paketquelle: nur statische Dateien, PHP wird hier nie ausgeführt
Options -Indexes -ExecCGI -Includes +FollowSymLinks
<FilesMatch "(?i)\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|shtml)$">
    SetHandler none
    Require all denied
</FilesMatch>
<FilesMatch "^\.(htaccess|user\.ini)$">
    Require all denied
</FilesMatch>
<FilesMatch "\.json$">
    Require all granted
</FilesMatch>
<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php7.c>
    php_flag engine off
</IfModule>
AddType application/vnd.android.package-archive .apk
AddType application/java-archive .jar
AddType application/json .json
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    Header set Access-Control-Allow-Origin "*"
</IfModule>
EOF
}
fd_apache() {   # dieselben Regeln fest im VirtualHost (zusätzlich zur .htaccess); bei Fehler zurück
    [ -f "$FD_VHOST" ] && command -v apache2ctl >/dev/null || return 0
    local new="$FD_APACHE.tmp" bak=""
    { echo "<Directory \"$WEB_DIR/fdroid\">"; fd_htaccess | grep -v '^#' | sed 's/^/    /'; echo "</Directory>"; } > "$new"
    if [ -f "$FD_APACHE" ] && cmp -s "$new" "$FD_APACHE" && grep -q 'ghostnode-fdroid' "$FD_VHOST"; then rm -f "$new"; return 0; fi
    [ -f "$FD_APACHE" ] && { bak="$FD_APACHE.bak"; cp -a "$FD_APACHE" "$bak"; }
    grep -q 'ghostnode-fdroid' "$FD_VHOST" || sed -i 's#^</VirtualHost>#    IncludeOptional /etc/apache2/ghostnode-fdroid*.conf\n</VirtualHost>#' "$FD_VHOST"
    mv -f "$new" "$FD_APACHE"; chmod 644 "$FD_APACHE"
    if ! apache2ctl configtest >/dev/null 2>&1; then
        if [ -n "$bak" ]; then mv -f "$bak" "$FD_APACHE"; else rm -f "$FD_APACHE"; fi
        warn "F-Droid: Apache-Regeln ungültig – zurückgenommen (die .htaccess im Ordner gilt weiter)."; return 0
    fi
    rm -f "$bak"; svc reload apache2 2>/dev/null || true
}
fd_on_rclone() { [ "$(findmnt -n -o FSTYPE -T "$1" 2>/dev/null | head -n 1)" = fuse.rclone ]; }   # Ordner liegt auf dem Zusatzspeicher (ghostnode speicher)?
fd_publish_rclone() {   # fd_publish_rclone ZIEL ZEIT VORHER – auf dem Zusatzspeicher (rclone mount): dort gibt es keine harten Links (rsync --link-dest
    # schlüge fehl bzw. lüde jedes Mal alles hoch) und chown wirkt nicht (--uid/--gid fest). Darum: vorherigen Stand per rename
    # (auf der Box ohne Kopie) zum neuen machen, „repo“ gleich darauf zeigen lassen (alter, vollständiger Stand), dann nur die Änderungen
    # in zwei Durchgängen: erst neue APKs/Bilder ohne Index, dann Index + Löschungen am Ende – Clients sehen nie einen Index ohne seine APKs.
    # shellcheck disable=SC2054   # „D0755,F0644“ ist ein Wert von --chmod, keine Liste
    local dst=$1 ts=$2 prev=$3 new="$1/.snap/$2" r=(-rlt --chmod=D0755,F0644 --exclude='*.php' --exclude='*.php[0-9]' --exclude='*.phtml' --exclude='*.phar' --exclude='.htaccess' --exclude='.user.ini')
    if [ -n "$prev" ] && [ "$prev" = "$new" ]; then :   # gleicher Name (zweiter Lauf in derselben Sekunde): weiter im selben Stand
    elif [ -n "$prev" ]; then
        mv -T "$prev" "$new" || { warn "F-Droid: vorherigen Stand nicht umbenennbar (Zusatzspeicher)."; return 1; }
        ln -sfn ".snap/$ts" "$dst/.repo.lnk" && mv -Tf "$dst/.repo.lnk" "$dst/repo" || { warn "F-Droid: Umschalten fehlgeschlagen."; return 1; }
    else install -d -m 0755 "$new" || return 1; fi
    local tmpd="$new/.index-neu" idx f
    rsync "${r[@]}" --exclude='/entry.jar' --exclude='/index*' --exclude='/.index-neu/' "$FD_WORK/repo/" "$new/" || { warn "F-Droid: Kopieren fehlgeschlagen (Zusatzspeicher) – alter Index bleibt."; return 1; }
    # Index unter vorläufigem Namen hochladen, erst wenn ALLE Dateien da sind umbenennen (entry.jar zuletzt – sie verweist auf index-v2.json):
    # ein abgebrochener Lauf lässt nie Index und entry.jar verschiedener Stände zurück, der alte Index bleibt bis dahin gültig
    idx=$(cd "$FD_WORK/repo" && find . -maxdepth 1 -type f \( -name entry.jar -o -name 'index*' \) -printf '%P\n' | LC_ALL=C sort)
    rm -rf "$tmpd"; mkdir -p "$tmpd" || return 1
    for f in $idx; do cp "$FD_WORK/repo/$f" "$tmpd/$f" || { rm -rf "$tmpd"; warn "F-Droid: Index nicht hochgeladen (Zusatzspeicher) – alter Index bleibt."; return 1; }; done
    for f in $idx; do [ "$f" = entry.jar ] || mv -f "$tmpd/$f" "$new/$f" || { warn "F-Droid: Index nicht umbenannt ($f)."; return 1; }; done
    mv -f "$tmpd/entry.jar" "$new/entry.jar" || { warn "F-Droid: entry.jar nicht umbenannt."; return 1; }
    rmdir "$tmpd" 2>/dev/null || rm -rf "$tmpd"
    # zuletzt die Löschungen (alte APKs) und Index-Dateien, die es nicht mehr gibt
    rsync "${r[@]}" --delete-after --exclude='/entry.jar' --exclude='/index*' --exclude='/.index-neu/' "$FD_WORK/repo/" "$new/" || { warn "F-Droid: Löschungen fehlgeschlagen (Zusatzspeicher) – neuer Index ist schon gültig."; return 1; }
    for f in "$new"/entry.jar "$new"/index*; do [ -e "$f" ] && [ ! -e "$FD_WORK/repo/${f##*/}" ] && rm -f "$f"; done
    if [ -e "$dst/repo" ] && [ ! -L "$dst/repo" ]; then mv "$dst/repo" "$dst/.snap/alt-$ts"; fi
    ln -sfn ".snap/$ts" "$dst/.repo.lnk" && mv -Tf "$dst/.repo.lnk" "$dst/repo" || { warn "F-Droid: Umschalten fehlgeschlagen."; return 1; }
    # kein Rückfall-Stand auf der Box (sonst doppelter Platz und jedes Mal alles hochladen): der vorherige Stand ist jetzt der neue
}
fd_publish() {   # repo/ atomar veröffentlichen: Kopie in .snap/<Zeit>, dann Link „repo“ per rename umhängen; Status für die Webseite
    local dst ts cur prev s fp
    dst=$(fd_web_dir)
    [ -n "$WEB_DIR" ] && [ -d "$WEB_DIR" ] || { warn "Webseiten-Ordner fehlt."; return 1; }
    [ -s "$FD_WORK/repo/index-v2.json" ] && [ -s "$FD_WORK/repo/entry.jar" ] || { warn "F-Droid: kein vollständiger Index (index-v2.json/entry.jar) – nichts veröffentlicht."; return 1; }
    fp=$(fd_fingerprint) || { warn "F-Droid: Fingerabdruck nicht lesbar."; return 1; }
    if fd_on_rclone "$dst"; then mkdir -p "$dst/.snap" || return 1   # Zusatzspeicher: Besitzer/Rechte setzt der Mount (--uid/--gid/--umask), kein chown/chmod
    else install -d -m 0755 "$dst" "$dst/.snap"; chown root:root "$dst" "$dst/.snap" 2>/dev/null || true; fi
    fd_htaccess > "$dst/.htaccess.tmp" && { chmod 644 "$dst/.htaccess.tmp" 2>/dev/null || true; } && mv -f "$dst/.htaccess.tmp" "$dst/.htaccess"
    ts=$(date +%Y%m%d-%H%M%S)-$$
    cur=$(readlink "$dst/repo" 2>/dev/null || true); prev=""; [ -n "$cur" ] && [ -d "$dst/$cur" ] && prev="$dst/$cur"
    if fd_on_rclone "$dst"; then fd_publish_rclone "$dst" "$ts" "$prev" || return 1
    else
    rsync -a --delete --chmod=D0755,F0644 --exclude='*.php' --exclude='*.php[0-9]' --exclude='*.phtml' --exclude='*.phar' --exclude='.htaccess' --exclude='.user.ini' \
        ${prev:+--link-dest="$prev"} "$FD_WORK/repo/" "$dst/.snap/$ts/" || { rm -rf "${dst:?}/.snap/$ts"; warn "F-Droid: Kopieren fehlgeschlagen."; return 1; }
    chown -R root:root "$dst/.snap/$ts" 2>/dev/null || true
    if [ -e "$dst/repo" ] && [ ! -L "$dst/repo" ]; then mv "$dst/repo" "$dst/.snap/alt-$ts"; fi   # alter Ordner statt Link
    ln -sfn ".snap/$ts" "$dst/.repo.lnk" && mv -Tf "$dst/.repo.lnk" "$dst/repo" || { warn "F-Droid: Umschalten fehlgeschlagen."; return 1; }
    fi
    for s in "$dst"/.snap/*; do   # aktueller + vorheriger Stand bleiben
        [ -d "$s" ] || continue
        [ "$s" = "$dst/.snap/$ts" ] || [ "$s" = "$prev" ] || rm -rf "${s:?}"
    done
    printf '{"fingerprint":"%s","repo_url":"https://%s/fdroid/repo","updated":%s,"tool":"%s","keep":%s}\n' "$fp" "$DOMAIN" "$(date +%s)" "${FD_TOOL_VERSION:-}" "$FD_KEEP" > "$dst/status.json.tmp"
    chmod 644 "$dst/status.json.tmp"; mv -f "$dst/status.json.tmp" "$dst/status.json"
    fd_apache
}
fd_cron_write() {
    cat > "$FD_CRON_FILE.tmp" <<'EOF'
# GhostNode – F-Droid-Paketquelle täglich aktualisieren (erzeugt von ghostnode-root.sh, „ghostnode fdroid aus“ entfernt es)
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
52 5 * * * root [ -x /usr/local/bin/ghostnode ] && ghostnode-run fdroid /usr/local/bin/ghostnode fdroid update
EOF
    chmod 644 "$FD_CRON_FILE.tmp"; mv -f "$FD_CRON_FILE.tmp" "$FD_CRON_FILE"
}
fd_update() {   # „update“ (auch aus „ghostnode update“ und dem Cron): Releases prüfen, APKs laden, Index signieren, veröffentlichen
    local json plan line bad=0 n=0 rc=0
    if declare -F sp_move_running >/dev/null && sp_move_running; then warn "F-Droid: Zusatzspeicher-Umzug läuft – Update übersprungen (nächster Lauf holt es nach)."; return 0; fi
    step "F-Droid-Paketquelle"
    fd_enabled || { warn "F-Droid: nicht eingerichtet – zuerst: ghostnode fdroid init"; return 2; }
    fd_tools || return 1
    install -d -m 0700 "$FD_WORK"; install -d -m 0755 "$FD_WORK/repo"; install -d -m 0700 "$FD_WORK/tmp"
    rm -f "$FD_WORK"/tmp/*.part "$FD_WORK"/tmp/*.part.* 2>/dev/null
    fd_config_write || return 1
    fd_metadata_write
    json=$(fd_releases) || { warn "F-Droid: Release-Liste nicht erreichbar (GitHub)."; return 1; }
    plan=$(fd_plan "$json") || { warn "F-Droid: Release-Liste unlesbar."; return 1; }
    while IFS=$'\t' read -r -a line; do
        [ "${#line[@]}" = 11 ] || continue
        n=$((n + 1)); fd_fetch "${line[@]}" || bad=$((bad + 1))
    done <<< "$plan"
    [ "$n" -gt 0 ] || warn "F-Droid: keine passenden APKs in den Releases gefunden."
    rm -rf "$FD_WORK/tmp/lists"
    fd_prune
    ( cd "$FD_WORK" && fd_env && exec fdroid update ) > "$FD_WORK/fdroid-update.log" 2>&1 || rc=$?
    chmod 600 "$FD_WORK/fdroid-update.log" 2>/dev/null || true
    if [ "$rc" != 0 ]; then
        warn "F-Droid: „fdroid update“ fehlgeschlagen (Protokoll: $FD_WORK/fdroid-update.log) – alter Stand bleibt online."
        grep -E 'ERROR|CRITICAL|Error|error:|Traceback|Exception|No such|not found' "$FD_WORK/fdroid-update.log" 2>/dev/null | grep -viE 'pass(word)?=' | tail -6 | cut -c1-220 | sed 's/^/      /'
        return 1
    fi
    fd_publish || return 1
    fd_cron_write
    ok "F-Droid-Paketquelle veröffentlicht: https://$DOMAIN/fdroid/repo ($(ls "$FD_WORK"/repo/*.apk 2>/dev/null | wc -l) APKs)"
    [ "$bad" = 0 ] || { warn "F-Droid: $bad APK(s) abgelehnt (siehe oben) – nicht in der Paketquelle."; return 3; }
    return 0
}
fd_status() {
    local dst; dst=$(fd_web_dir)
    step "F-Droid-Paketquelle"
    if [ -s "$FD_KEYSTORE" ]; then ok "Signier-Schlüssel: $FD_KEYSTORE ($(stat -c '%a %U' "$FD_KEYSTORE"))$([ -s "$FD_SECRETS" ] && echo " · Passwort-Datei $(stat -c %a "$FD_SECRETS")")"
    else warn "Nicht eingerichtet – ghostnode fdroid init"; return 0; fi
    local fp; fp=$(fd_fingerprint 2>/dev/null) && ok "Fingerabdruck: $fp" || warn "Fingerabdruck nicht lesbar"
    command -v fdroid >/dev/null && ok "fdroidserver $(fdroid --version 2>/dev/null | grep -oE '[0-9]+(\.[0-9]+)+' | head -1)" || warn "fdroidserver fehlt (wird beim update installiert)"
    if [ -s "$dst/status.json" ]; then ok "Veröffentlicht: https://$DOMAIN/fdroid/repo · Stand $(date -d "@$(grep -oE '"updated":[0-9]+' "$dst/status.json" | cut -d: -f2)" '+%d.%m.%Y %H:%M' 2>/dev/null)"
    else warn "Noch nicht veröffentlicht – ghostnode fdroid update"; fi
    [ -L "$dst/repo" ] && [ -s "$dst/repo/index-v2.json" ] && python3 -I - "$dst/repo/index-v2.json" <<'PY' 2>/dev/null | sed 's/^/  /'
import json, sys
try: d = json.load(open(sys.argv[1], encoding='utf-8'))
except Exception: sys.exit(0)
for pid, p in sorted((d.get('packages') or {}).items()):
    vs = sorted(((v.get('manifest') or {}).get('versionCode', 0), (v.get('manifest') or {}).get('versionName', '?')) for v in (p.get('versions') or {}).values())
    print(pid + ': ' + ', '.join(str(n) for _, n in reversed(vs)))
PY
    [ -f "$FD_CRON_FILE" ] && ok "Täglich aktualisiert ($FD_CRON_FILE)" || warn "Kein täglicher Lauf geplant"
}
fd_check() {   # für „ghostnode check“
    fd_enabled || return 0
    local m t
    m=$(stat -c %a "$FD_KEYSTORE"); [ "$m" = 600 ] && [ "$(stat -c %a "$FD_SECRETS")" = 600 ] && ok "F-Droid: Signier-Schlüssel nur für root" || fail "F-Droid: Signier-Schlüssel hat Rechte $m (soll 600)"
    t=$(grep -oE '"updated":[0-9]+' "$(fd_web_dir)/status.json" 2>/dev/null | cut -d: -f2)
    if [ -n "$t" ] && [ $(( $(date +%s) - t )) -lt 172800 ]; then ok "F-Droid-Paketquelle aktuell ($(date -d "@$t" '+%d.%m. %H:%M'))"; else warn "F-Droid-Paketquelle seit über 2 Tagen nicht aktualisiert – ghostnode fdroid update"; fi
    local c; c=$(http_code "$DOMAIN" "/fdroid/repo/index-v2.json"); [ "$c" = 200 ] && ok "F-Droid-Index erreichbar" || fail "F-Droid-Index /fdroid/repo/index-v2.json → $c"
}
fd_off() {   # „aus“: aus der Webseite nehmen + Cron weg; Schlüssel und Arbeitsordner bleiben (gleicher Fingerabdruck beim Wiedereinschalten)
    local dst; dst=$(fd_web_dir)
    [ -n "$WEB_DIR" ] && [ "$dst" = "$WEB_DIR/fdroid" ] || die "Webseiten-Ordner unklar – nichts gelöscht."
    rm -rf "${dst:?}"; rm -f "$FD_CRON_FILE"
    if [ -f "$FD_APACHE" ]; then rm -f "$FD_APACHE"; command -v apache2ctl >/dev/null && apache2ctl configtest >/dev/null 2>&1 && { svc reload apache2 2>/dev/null || true; }; fi
    ok "F-Droid-Paketquelle aus der Webseite genommen. Schlüssel ($FD_DIR) und Arbeitsordner bleiben – wieder an: ghostnode fdroid update"
}
cmd_fdroid() {   # ghostnode fdroid [status|init|update|aus]
    local pos=() a rc=0
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) fd_status ;;
        init|einrichten) fd_init ;;
        update) fd_update || rc=$?; [ "$rc" = 0 ] || exit "$rc" ;;
        aus|off|remove) fd_off ;;
        *) die "Aufruf: ghostnode fdroid [status|init|update|aus]" ;;
    esac
}
# <<< gn-fdroid
