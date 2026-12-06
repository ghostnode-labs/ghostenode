# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-pma: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# ---------------------------------------------------------------- phpMyAdmin (Admin → 🗄 Datenbank (phpMyAdmin), nur mit MariaDB/MySQL)
# Feste Version + Prüfsumme + Fingerabdruck des Release-Schlüssels stehen HIER (Lizenz: GPL-2.0, offizielle Dateien von files.phpmyadmin.net).
# Neue Version: PMA_VERSION und PMA_SHA256 ändern (Prüfsumme aus der offiziellen .sha256-Datei, Signatur mit gpg geprüft).
PMA_VERSION=5.2.3
PMA_SHA256=12ba1c425fa4071abbd4e7668c9ebdeac0b0755a467a6d6d5026122bb47c102b
PMA_GPG_FPR=3D06A59ECE730EB71B511C17CE752F178259BD92   # Isaac Bennetch (phpMyAdmin Release-Manager) – Hauptschlüssel
PMA_URL=${PMA_URL:-https://files.phpmyadmin.net/phpMyAdmin}
PMA_KEYRING_URL=${PMA_KEYRING_URL:-https://files.phpmyadmin.net/phpmyadmin.keyring}
PMA_BASE=/opt/ghostnode
PMA_LINK=$PMA_BASE/phpmyadmin
PMA_ENV=$CONF_DIR/pma.env                       # Pfad-Geheimnis, Sitzungsname, DB-Zugang – nur root + Webseiten-Dienst (0640 root:ghostnode)
PMA_BF=$CONF_DIR/pma-blowfish.secret            # Schlüssel für die Cookies von phpMyAdmin (einmal erzeugt, nie im Git)
PMA_STATE=/var/lib/ghostnode/pma                # sessions/ (Anmeldung) + tmp/ (Cache von phpMyAdmin)
PMA_APACHE=/etc/apache2/ghostnode-pma.conf      # wird im VirtualHost der Webseite eingebunden (IncludeOptional)
PMA_VARS=(PMA_INSTALLED PMA_PINNED PMA_PREV PMA_UPDATED PMA_PATH PMA_SESSION PMA_SAVE_PATH PMA_DIR PMA_DB_USER PMA_DB_PASS PMA_DB_HOST PMA_DB_NAME)

# >>> gn-pma (phpMyAdmin-Anmeldung über die Webseite: pma_*, setup_pma, cmd_pma – die PMA_*-Konstanten stehen am Anfang dieser Datei)
pma_site_db() {   # Name der MySQL-Datenbank, die die Webseite wirklich benutzt (leer = SQLite)
    local cfg="$WEB_DIR/data/config.php"
    [ -f "$cfg" ] || return 0
    php -r '$r = (string)file_get_contents($argv[1]); $j = json_decode(substr($r, (int)strpos($r, "\n") + 1), true); if (is_array($j) && ($j["driver"] ?? "") === "mysql") echo preg_replace("/[^A-Za-z0-9_]/", "", (string)($j["name"] ?? ""));' "$cfg" 2>/dev/null || true
}
pma_applicable() {   # 0 = phpMyAdmin passt hier (Webseite auf diesem Server + MariaDB/MySQL), sonst Grund in PMA_SKIP
    PMA_SKIP=""
    if ! want web; then PMA_SKIP="Webseite läuft nicht auf diesem Server (Rolle „${ROLE:-?}“)"; return 1; fi
    if [ "${DB_ENGINE:-}" != mariadb ]; then PMA_SKIP="Webseite nutzt SQLite – phpMyAdmin gibt es nur mit MariaDB/MySQL"; return 1; fi
    if [ -z "$(pma_site_db)" ]; then PMA_SKIP="Webseite nutzt (noch) SQLite (data/config.php) – erst auf MariaDB umziehen: $0 usedb"; return 1; fi
    return 0
}
pma_load() { if [ -f "$PMA_ENV" ] && conf_source_ok "$PMA_ENV"; then . "$PMA_ENV"; fi; return 0; }
pma_save() { save_kv "$PMA_ENV" "${PMA_VARS[@]}"; chown root:"$APP_USER" "$PMA_ENV"; chmod 640 "$PMA_ENV"; }
pma_fetch() {   # pma_fetch VERSION ZIEL – herunterladen, Prüfsumme (fest + offizielle .sha256) und Signatur prüfen, entpacken
    local v=$1 dst=$2 w f sum gh st
    w=$(mktemp -d /var/tmp/ghostnode-pma.XXXXXX)
    f="phpMyAdmin-$v-all-languages.tar.gz"
    curl -fsSL --proto '=https' --tlsv1.2 -m 300 -o "$w/$f" "$PMA_URL/$v/$f" \
        && curl -fsSL --proto '=https' --tlsv1.2 -m 60 -o "$w/$f.sha256" "$PMA_URL/$v/$f.sha256" \
        || { rm -rf "$w"; warn "phpMyAdmin $v: Download von ${PMA_URL%%/phpMyAdmin*} fehlgeschlagen (Netz/Firewall?) – nichts geändert."; return 1; }
    sum=$(sha256sum "$w/$f" | awk '{print $1}')
    if [ "$sum" != "$(awk '{print $1; exit}' "$w/$f.sha256")" ]; then rm -rf "$w"; fail "phpMyAdmin $v: Prüfsumme passt NICHT zur offiziellen .sha256 – abgebrochen."; return 1; fi
    if [ "$v" = "$PMA_VERSION" ] && [ "$sum" != "$PMA_SHA256" ]; then rm -rf "$w"; fail "phpMyAdmin $v: Prüfsumme passt NICHT zur im Script festgelegten – abgebrochen."; return 1; fi
    ok "Prüfsumme SHA-256 stimmt ($sum)"
    if command -v gpg >/dev/null; then
        gh=$(mktemp -d "$w/gnupg.XXXX"); chmod 700 "$gh"
        if ! curl -fsSL --proto '=https' -m 60 -o "$w/$f.asc" "$PMA_URL/$v/$f.asc" || ! curl -fsSL --proto '=https' -m 60 -o "$w/pma.keyring" "$PMA_KEYRING_URL"; then
            rm -rf "$w"; fail "phpMyAdmin $v: Signatur/Schlüsselbund nicht abrufbar – abgebrochen (keine Installation ohne Prüfung)."; return 1
        fi
        GNUPGHOME=$gh gpg -q --batch --import "$w/pma.keyring" >/dev/null 2>&1 || true
        st=$(GNUPGHOME=$gh gpg --batch --status-fd 1 --verify "$w/$f.asc" "$w/$f" 2>/dev/null || true)
        if grep -qE '^\[GNUPG:\] (BADSIG|ERRSIG|EXPKEYSIG|REVKEYSIG)' <<<"$st" \
           || ! awk -v fpr="$PMA_GPG_FPR" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==fpr || $NF==fpr) {f=1} END {exit !f}' <<<"$st"; then
            rm -rf "$w"; fail "phpMyAdmin $v: Signatur ungültig oder nicht vom festgelegten Release-Schlüssel ($PMA_GPG_FPR) – abgebrochen."; return 1
        fi
        ok "Signatur gültig (Release-Schlüssel $PMA_GPG_FPR)"
    else warn "gpg fehlt – Signatur nicht geprüft (Prüfsumme ist im Script festgelegt und stimmt)"; fi
    # entpacken: nur der eine Ordner, keine absoluten Pfade/„..“, Dateien gehören root (Webseiten-Dienst kann den Code nicht ändern)
    tar -tzf "$w/$f" > "$w/list" || { rm -rf "$w"; fail "phpMyAdmin $v: Archiv unlesbar – abgebrochen."; return 1; }
    if grep -qvE "^phpMyAdmin-$v-all-languages(/|$)" "$w/list" || grep -qE '(^|/)\.\.(/|$)' "$w/list"; then rm -rf "$w"; fail "phpMyAdmin $v: Archiv enthält unerwartete Pfade – abgebrochen."; return 1; fi
    rm -rf "$dst.tmp"; mkdir -p "$dst.tmp"
    tar -xzf "$w/$f" -C "$dst.tmp" --strip-components=1 --no-same-owner --no-same-permissions || { rm -rf "$w" "$dst.tmp"; fail "phpMyAdmin $v: Entpacken fehlgeschlagen."; return 1; }
    chown -R root:root "$dst.tmp"; find "$dst.tmp" -type d -exec chmod 755 {} +; find "$dst.tmp" -type f -exec chmod 644 {} +
    rm -rf "$dst.tmp/setup" "$dst.tmp/test" 2>/dev/null || true   # Einrichtungs-Assistent wird nie gebraucht (zusätzlich per Apache gesperrt)
    rm -rf "$dst"; mv "$dst.tmp" "$dst"; rm -rf "$w"
    ok "phpMyAdmin $v entpackt nach $dst"
}
pma_config() {   # pma_config ORDNER – config.inc.php aus der Vorlage (enthält keine Geheimnisse: die werden zur Laufzeit aus /etc/ghostnode gelesen)
    local d=$1
    cat > "$d/config.inc.php.tmp" <<EOF
<?php
/* erzeugt von ghostnode-root.sh ($(date '+%d.%m.%Y %H:%M')) – Änderungen hier werden bei „ghostnode pma update“ überschrieben.
 * Anmeldung NUR über die Webseite (Admin → Datenbank (phpMyAdmin) → pma.php, Recht database.admin). Zugangsdaten stehen nie hier. */
\$gnBf = @file_get_contents('$PMA_BF');
\$cfg['blowfish_secret'] = (is_string(\$gnBf) && preg_match('/^[0-9a-f]{64}\$/', trim(\$gnBf))) ? sodium_hex2bin(trim(\$gnBf)) : random_bytes(32);
unset(\$gnBf);
\$gnHttps = (!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off') || ((\$_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
// Anmeldung der Webseite: Leerlauf > 24 min oder älter als 8 h → Sitzungsdatei löschen (phpMyAdmin schickt dann zurück zur Webseite)
\$gnSid = (string)(\$_COOKIE['$PMA_SESSION'] ?? '');
if (\$gnSid !== '' && preg_match('/^[A-Za-z0-9,-]{16,128}\$/', \$gnSid)) {
    \$gnF = '$PMA_SAVE_PATH/sess_' . \$gnSid;
    \$gnRaw = is_file(\$gnF) ? (string)@file_get_contents(\$gnF) : '';
    if (\$gnRaw !== '' && ((time() - (int)@filemtime(\$gnF) > 1440) || (preg_match('/gn_exp\|i:(\d+);/', \$gnRaw, \$gnM) && (int)\$gnM[1] < time()))) @unlink(\$gnF);
}
unset(\$gnSid, \$gnF, \$gnRaw, \$gnM);
\$i = 1;
\$cfg['Servers'][\$i]['auth_type'] = 'signon';
\$cfg['Servers'][\$i]['SignonSession'] = '$PMA_SESSION';
\$cfg['Servers'][\$i]['SignonURL'] = '/pma.php';
\$cfg['Servers'][\$i]['LogoutURL'] = '/pma.php?logout=1';
\$cfg['Servers'][\$i]['SignonCookieParams'] = ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => \$gnHttps, 'httponly' => true, 'samesite' => 'Strict'];
\$cfg['Servers'][\$i]['host'] = '$PMA_DB_HOST';
\$cfg['Servers'][\$i]['compress'] = false;
\$cfg['Servers'][\$i]['AllowRoot'] = false;
\$cfg['Servers'][\$i]['AllowNoPassword'] = false;
\$cfg['Servers'][\$i]['only_db'] = ['$PMA_DB_NAME'];
\$cfg['Servers'][\$i]['hide_db'] = '^(information_schema|performance_schema|mysql|sys)\$';
\$cfg['AllowArbitraryServer'] = false;
\$cfg['LoginCookieValidity'] = 1440;
\$cfg['LoginCookieStore'] = 0;
\$cfg['LoginCookieDeleteAll'] = true;
\$cfg['CookieSameSite'] = 'Strict';
\$cfg['SessionSavePath'] = '$PMA_SAVE_PATH';
\$cfg['TempDir'] = '$PMA_STATE/tmp';
\$cfg['UploadDir'] = '';
\$cfg['SaveDir'] = '';
\$cfg['ZeroConf'] = false;
\$cfg['PmaNoRelation_DisableWarning'] = true;
\$cfg['VersionCheck'] = false;
\$cfg['SendErrorReports'] = 'never';
\$cfg['ShowPhpInfo'] = false;
\$cfg['ShowChgPassword'] = false;
\$cfg['ShowCreateDb'] = false;
\$cfg['ShowGitRevision'] = false;
\$cfg['ThemeDefault'] = 'pmahomme';
\$cfg['DefaultLang'] = 'de';
unset(\$gnHttps);
EOF
    chown root:"$APP_USER" "$d/config.inc.php.tmp"; chmod 640 "$d/config.inc.php.tmp"; mv "$d/config.inc.php.tmp" "$d/config.inc.php"
}
pma_apache() {   # Include für den VirtualHost der Webseite schreiben, Konfiguration prüfen, bei Fehler alles zurücknehmen
    local vh=/etc/apache2/sites-available/ghostnode.conf new="$PMA_APACHE.new" bak="" vbak=""
    [ -f "$vh" ] || { fail "Apache-VirtualHost $vh fehlt – zuerst: $0 install"; return 1; }
    cat > "$new" <<EOF
# erzeugt von ghostnode-root.sh – phpMyAdmin nur unter einem geheimen Pfad und nur mit der Anmelde-Sitzung der Webseite (pma.php)
Alias "$PMA_PATH" "$PMA_LINK/"
<DirectoryMatch "^$PMA_BASE/phpmyadmin(-[0-9][0-9A-Za-z.-]*)?/">
    Options -Indexes +FollowSymLinks
    AllowOverride None
    DirectoryIndex index.php
    Require all granted
    <FilesMatch "(?i)(^(ChangeLog|LICENSE|README|RELEASE-DATE-.*|CONTRIBUTING\.md|composer\.(json|lock)|package\.json|yarn\.lock|config\.(sample\.)?inc\.php)$|\.(md|txt|lock|dist|sh|twig|sql|json|yml|xml)$)">
        Require all denied
    </FilesMatch>
</DirectoryMatch>
<DirectoryMatch "^$PMA_BASE/phpmyadmin(-[0-9][0-9A-Za-z.-]*)?/(setup|libraries|templates|vendor|sql|po|locale|test|tmp|examples)(/|$)">
    Require all denied
</DirectoryMatch>
<Location "$PMA_PATH">
    # ohne das Anmelde-Cookie der Webseite (nur pma.php setzt es) gibt es nichts – auch keine Bilder oder Skripte
    <If "%{HTTP_COOKIE} !~ /(^|;\\s*)$PMA_SESSION=[A-Za-z0-9,-]{16,128}(;|\$)/">
        Require all denied
    </If>
    Header always set X-Robots-Tag "noindex, nofollow, noarchive"
    Header always set Referrer-Policy "same-origin"
</Location>
EOF
    [ -f "$PMA_APACHE" ] && { bak=$(mktemp /var/tmp/ghostnode-pma-apache.XXXXXX); cp -a "$PMA_APACHE" "$bak"; }
    if ! grep -q 'ghostnode-pma' "$vh"; then
        vbak=$(mktemp /var/tmp/ghostnode-vhost.XXXXXX); cp -a "$vh" "$vbak"
        sed -i 's#^</VirtualHost>#    IncludeOptional /etc/apache2/ghostnode-pma*.conf\n</VirtualHost>#' "$vh"
    fi
    mv "$new" "$PMA_APACHE"; chmod 644 "$PMA_APACHE"
    if ! apache2ctl configtest >/dev/null 2>&1; then
        local why; why=$(apache2ctl configtest 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$PMA_APACHE"; else rm -f "$PMA_APACHE"; fi
        [ -n "$vbak" ] && mv "$vbak" "$vh"
        fail "Apache-Konfiguration für phpMyAdmin fehlerhaft – zurückgenommen, nichts verändert: $why"; return 1
    fi
    rm -f "$bak" "$vbak"
    svc reload apache2 2>/dev/null || svc restart apache2
    return 0
}
pma_probe() {   # ohne Anmelde-Cookie gesperrt? mit Cookie → phpMyAdmin schickt zur Anmeldung der Webseite?
    local c1 c2
    c1=$(http_code "$DOMAIN" "$PMA_PATH")
    c2=$(lcurl "$DOMAIN" "$PMA_PATH" -o /dev/null -w '%{http_code} %{redirect_url}' -H "Cookie: $PMA_SESSION=probe0000000000000000000000" 2>/dev/null) || true
    [ "$c1" = 403 ] && ok "phpMyAdmin ohne Anmeldung gesperrt (403)" || fail "phpMyAdmin ohne Anmeldung antwortet mit $c1 (erwartet 403)"
    [ "$(http_code "$DOMAIN" "${PMA_PATH}setup/")" = 403 ] && ok "setup/ gesperrt" || true
    [[ "$c2" =~ ^30[0-9].*pma\.php ]] && ok "phpMyAdmin läuft und schickt zur Anmeldung der Webseite (pma.php)" || warn "phpMyAdmin-Antwort mit Test-Cookie: ${c2:-000} (erwartet Weiterleitung auf /pma.php)"
}
setup_pma() {   # setup_pma [force] – idempotent: von install und update aufgerufen, außerdem „ghostnode pma update“
    step "phpMyAdmin $PMA_VERSION (Admin → Datenbank)"
    if ! pma_applicable; then ok "übersprungen: $PMA_SKIP"; return 0; fi
    command -v php >/dev/null || { warn "Kein PHP – phpMyAdmin später mit „$0 pma update“."; return 0; }
    local PV mods; PV=$(php_ver); mods=$(php -m)
    for m in mysqli mbstring xml zip gd sodium; do grep -qix "$m" <<<"$mods" || apt-get install -y -qq "php$PV-$([ "$m" = mysqli ] && echo mysql || echo "$m")" >/dev/null 2>&1 || true; done
    grep -qix mysqli <<<"$(php -m)" || { fail "PHP-Erweiterung mysqli fehlt (php$PV-mysql) – phpMyAdmin nicht eingerichtet."; return 0; }
    php -r 'exit(version_compare(PHP_VERSION, "8.4.0", ">=") ? 1 : 0);' || echo "  ℹ PHP $PV: phpMyAdmin $PMA_VERSION ist die neueste Version, offiziell aber nur bis PHP 8.3 freigegeben – die Funktionsprüfungen unten zeigen, ob es läuft. Neuere Version: PMA_VERSION/PMA_SHA256 im Script."   # Stand 2026-11: 5.2.3 ist aktuell (version.json: <8.4); kein Warnpunkt, solange es nichts Neueres gibt
    pma_load
    PMA_PINNED=$PMA_VERSION
    PMA_DB_NAME=$(pma_site_db); PMA_DB_HOST=${PMA_DB_HOST:-localhost}; PMA_DB_USER=ghostnode_pma
    [[ "${PMA_PATH:-}" =~ ^/pma-[A-Za-z0-9]{24,}/$ ]] || PMA_PATH="/pma-$(rand 32)/"
    [[ "${PMA_SESSION:-}" =~ ^GNPMA[A-Za-z0-9]{16,}$ ]] || PMA_SESSION="GNPMA$(rand 20)"
    local pw=${PMA_DB_PASS:-}; [ "${#pw}" -ge 24 ] || PMA_DB_PASS=$(rand 40)   # bleibt bei Updates erhalten
    PMA_SAVE_PATH=$PMA_STATE/sessions
    if [ ! -s "$PMA_BF" ]; then ( umask 077; openssl rand -hex 32 > "$PMA_BF.tmp" ) && mv "$PMA_BF.tmp" "$PMA_BF"; ok "Cookie-Schlüssel für phpMyAdmin erzeugt ($PMA_BF)"; fi
    chown root:"$APP_USER" "$PMA_BF"; chmod 640 "$PMA_BF"
    install -d -m 0750 -o root -g "$APP_USER" "$PMA_STATE"
    install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$PMA_STATE/sessions" "$PMA_STATE/tmp"
    install -d -m 0755 "$PMA_BASE"
    # Code: feste Version, alte Version bleibt für „ghostnode pma rollback“
    local dir=$PMA_BASE/phpmyadmin-$PMA_VERSION cur=""
    [ -L "$PMA_LINK" ] && cur=$(readlink -f "$PMA_LINK")
    if [ ! -f "$dir/index.php" ] || [ "${1:-}" = force ]; then
        pma_fetch "$PMA_VERSION" "$dir" || return 0
        PMA_UPDATED=$(date '+%Y-%m-%d %H:%M')
    fi
    [ -n "$cur" ] && [ "$cur" != "$dir" ] && [ -d "$cur" ] && PMA_PREV=${cur##*/phpmyadmin-}
    PMA_DIR=$PMA_LINK; PMA_INSTALLED=$PMA_VERSION; PMA_UPDATED=${PMA_UPDATED:-$(date '+%Y-%m-%d %H:%M')}
    pma_config "$dir"
    # Datenbank-Benutzer nur für die Datenbank der Webseite: ALL dort, kein GRANT, keine globalen Rechte
    if ! mysql --protocol=socket -uroot <<EOF
CREATE USER IF NOT EXISTS '$PMA_DB_USER'@'localhost' IDENTIFIED BY '$PMA_DB_PASS';
ALTER USER '$PMA_DB_USER'@'localhost' IDENTIFIED BY '$PMA_DB_PASS';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$PMA_DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$PMA_DB_NAME\`.* TO '$PMA_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    then fail "Datenbank-Benutzer $PMA_DB_USER konnte nicht angelegt werden (läuft MariaDB?)"; return 0; fi
    ok "Datenbank-Benutzer „$PMA_DB_USER“: nur Datenbank „$PMA_DB_NAME“, ohne GRANT und ohne globale Rechte"
    # Symlink umstellen (atomar) und Apache-Include; geht Apache nicht, zurück auf die alte Version
    ln -sfn "$dir" "$PMA_LINK.new" && mv -T "$PMA_LINK.new" "$PMA_LINK"
    if ! pma_apache; then [ -n "$cur" ] && [ -d "$cur" ] && { ln -sfn "$cur" "$PMA_LINK.new" && mv -T "$PMA_LINK.new" "$PMA_LINK"; }; return 0; fi
    pma_save   # erst jetzt: die Webseite zeigt „bereit“ nur, wenn Apache den Pfad wirklich ausliefert
    # alte Versionen aufräumen: aktuelle + eine vorherige bleiben
    local d; for d in "$PMA_BASE"/phpmyadmin-*; do [ -d "$d" ] || continue; case "${d##*/phpmyadmin-}" in "$PMA_VERSION"|"${PMA_PREV:-}") ;; *) rm -rf "$d" ;; esac; done
    # Sitzungen von phpMyAdmin und der Anmeldung: nach 1 h ohne Nutzung weg (Debian räumt eigene Sitzungsordner nicht auf)
    printf '# erzeugt von ghostnode-root.sh – alte phpMyAdmin-Sitzungen löschen\n*/15 * * * * root find %s -type f -name "sess_*" -mmin +60 -delete 2>/dev/null\n' "$PMA_STATE/sessions" > /etc/cron.d/ghostnode-pma
    chmod 644 /etc/cron.d/ghostnode-pma
    ok "phpMyAdmin $PMA_VERSION bereit – öffnen nur über Admin → 🗄 Datenbank (phpMyAdmin)$([ -n "${PMA_PREV:-}" ] && echo "; vorherige Version $PMA_PREV bleibt für „$0 pma rollback“")"
    pma_probe
}
cmd_pma() {   # ghostnode pma [status|update|rollback|remove]
    local sub=status a
    for a in "${ARGS[@]}"; do [[ "$a" == -* ]] || { sub=$a; break; }; done
    case "$sub" in
        status)
            step "phpMyAdmin"
            pma_load
            if ! pma_applicable; then ok "nicht eingerichtet: $PMA_SKIP"; return 0; fi
            if [ -f "${PMA_DIR:-$PMA_LINK}/index.php" ]; then
                ok "installiert: ${PMA_INSTALLED:-?} (im Script festgelegt: $PMA_VERSION$([ "${PMA_INSTALLED:-}" != "$PMA_VERSION" ] && echo " → „$0 pma update“"))"
                ok "letztes Update: ${PMA_UPDATED:-?} · vorherige Version: ${PMA_PREV:-keine} · DB-Benutzer: ${PMA_DB_USER:-?} → Datenbank ${PMA_DB_NAME:-?}"
                ok "Adresse: https://$DOMAIN${PMA_PATH:-?} (geheim; öffnen nur über Admin → 🗄 Datenbank (phpMyAdmin))"
                pma_probe
            else ok "noch nicht installiert – einrichten: $0 pma update"; fi ;;
        update|install) if [[ " ${ARGS[*]} " == *" --force "* ]]; then setup_pma force; else setup_pma; fi ;;
        rollback)
            pma_load
            [ -n "${PMA_PREV:-}" ] && [ -f "$PMA_BASE/phpmyadmin-$PMA_PREV/index.php" ] || die "Keine vorherige Version vorhanden."
            ln -sfn "$PMA_BASE/phpmyadmin-$PMA_PREV" "$PMA_LINK.new" && mv -T "$PMA_LINK.new" "$PMA_LINK"
            local t=${PMA_INSTALLED:-}; PMA_INSTALLED=$PMA_PREV; PMA_PREV=$t; PMA_UPDATED=$(date '+%Y-%m-%d %H:%M'); pma_config "$PMA_BASE/phpmyadmin-$PMA_INSTALLED"; pma_save
            svc reload apache2 2>/dev/null || true
            ok "phpMyAdmin zurück auf $PMA_INSTALLED (beim nächsten „update“ wieder $PMA_VERSION)" ;;
        remove|entfernen)
            if [ "$YES" != 1 ] && [ -t 0 ]; then read -r -p "  phpMyAdmin entfernen (Dateien, Apache-Eintrag, DB-Benutzer ghostnode_pma)? Daten der Webseite bleiben. [j/N] " a; [[ "$a" =~ ^[jJyY] ]] || { warn "abgebrochen"; return 0; }; fi
            pma_load
            rm -f "$PMA_APACHE" /etc/cron.d/ghostnode-pma
            apache2ctl configtest >/dev/null 2>&1 && { svc reload apache2 2>/dev/null || true; }
            mysql --protocol=socket -uroot -e "DROP USER IF EXISTS '${PMA_DB_USER:-ghostnode_pma}'@'localhost'" 2>/dev/null || true
            rm -rf "$PMA_LINK" "$PMA_BASE"/phpmyadmin-* "$PMA_STATE" "$PMA_ENV" "$PMA_BF"
            ok "phpMyAdmin entfernt (Webseiten-Daten unverändert)" ;;
        *) die "Aufruf: ghostnode pma [status|update|rollback|remove]" ;;
    esac
}
# <<< gn-pma
