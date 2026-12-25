# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-migrate: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-migrate (Umzug von Plesk: mig_extract, mig_sql, mig_src_from_archive, cmd_migrate)
# ---------------------------------------------------------------- Umzug von Plesk (MySQL + Dateien)
mig_extract() {   # mig_extract ARCHIV ZIEL – Zip oder Tar sicher entpacken (keine absoluten Pfade, kein „..“, keine Links)
    python3 - "$1" "$2" <<'PY'
import sys, os, zipfile, tarfile
src, dst = sys.argv[1], os.path.realpath(sys.argv[2])
def safe(n):
    p = os.path.realpath(os.path.join(dst, n))
    return p == dst or p.startswith(dst + os.sep)
if zipfile.is_zipfile(src):
    with zipfile.ZipFile(src) as z:
        for i in z.infolist():
            if not safe(i.filename) or (i.external_attr >> 16) & 0o170000 == 0o120000: continue
            z.extract(i, dst)
else:
    with tarfile.open(src) as t:
        for m in t.getmembers():
            if (m.isfile() or m.isdir()) and safe(m.name): t.extract(m, dst, set_attrs=False)
PY
}
mig_sql() {   # Datenbank-Export → $1 (reines SQL)
    local out=$1 tmp
    if [ -n "$MIG_FROM" ]; then
        [ -n "$MIG_SRC_DB" ] && [ -n "$MIG_SRC_USER" ] || die "Für --from bitte auch --src-db=NAME und --src-user=BENUTZER angeben."
        local pw="${MIG_SRC_PASS:-}"
        if [ -z "$pw" ]; then [ -t 0 ] || die "Passwort fehlt (MIG_SRC_PASS setzen oder im Terminal starten)."; read -r -s -p "  Passwort der Plesk-Datenbank ($MIG_SRC_USER@$MIG_FROM): " pw; echo; fi
        tmp=$(mktemp); chmod 600 "$tmp"
        printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\n' "$MIG_FROM" "$MIG_SRC_PORT" "$MIG_SRC_USER" "${pw//\"/\\\"}" > "$tmp"
        ok "Hole die Datenbank „$MIG_SRC_DB“ direkt von $MIG_FROM …"
        if ! mysqldump --defaults-extra-file="$tmp" --single-transaction --quick --skip-lock-tables --no-tablespaces --default-character-set=utf8mb4 "$MIG_SRC_DB" > "$out" 2>"$out.err"; then
            rm -f "$tmp"; die "Plesk-MySQL nicht erreichbar oder Zugang falsch: $(tail -1 "$out.err") – in Plesk für den Datenbank-Benutzer Fernzugriff erlauben (oder Export-Datei mit --db nutzen)."
        fi
        rm -f "$tmp" "$out.err"; return
    fi
    [ -f "$MIG_DB" ] || die "Datenbank-Export nicht gefunden: $MIG_DB"
    case "$MIG_DB" in
        *.gz) gunzip -c "$MIG_DB" > "$out" ;;
        *.zip)
            tmp=$(mktemp -d); mig_extract "$MIG_DB" "$tmp"
            local f; f=$(find "$tmp" -type f -name '*.sql' -printf '%s %p\n' | sort -rn | head -1 | cut -d' ' -f2-)
            [ -n "$f" ] || die "Im Zip ist keine .sql-Datei."
            mv "$f" "$out"; rm -r "$tmp" ;;
        *) cp "$MIG_DB" "$out" ;;
    esac
}
mig_src_from_archive() {   # Plesk-Datenbankzugang aus data/config.php im Datei-Archiv lesen → MIG_SRC_*
    local j
    j=$(python3 - "$MIG_FILES" <<'PY'
import sys, zipfile, tarfile, json, re
src = sys.argv[1]; raw = None
def pick(names): return next((n for n in names if re.search(r'(^|/)data/config\.php$', n)), None)
if zipfile.is_zipfile(src):
    z = zipfile.ZipFile(src); n = pick(z.namelist()); raw = z.read(n) if n else None
else:
    t = tarfile.open(src); n = pick(t.getnames()); raw = t.extractfile(n).read() if n else None
if not raw: sys.exit(2)
txt = raw.decode('utf-8', 'replace'); i = txt.find('{')
c = json.loads(txt[i:]) if i >= 0 else {}
if c.get('driver') != 'mysql': sys.exit(3)
print('\t'.join(str(c.get(k, '')) for k in ('host', 'port', 'name', 'user', 'pass', 'prefix')))
PY
) || case $? in 2) die "Kein Datenbank-Export angegeben und keine data/config.php im Archiv – bitte --db=/root/export.zip angeben." ;;
                 3) die "Die Webseite auf Plesk nutzt SQLite, nicht MySQL – dann reicht --files (die Datenbank liegt in data/)." ;;
                 *) die "data/config.php im Archiv nicht lesbar." ;; esac
    local h p
    IFS=$'\t' read -r h p MIG_SRC_DB MIG_SRC_USER MIG_SRC_PASS _ <<< "$j"
    MIG_SRC_PORT=${p:-3306}; export MIG_SRC_PASS
    if [ -z "$MIG_FROM" ]; then
        case "$h" in localhost|127.0.0.1|::1|"") die "Die Plesk-Datenbank lauscht dort nur lokal ($h). Adresse des Plesk-Servers mit --from=… angeben (z. B. --from=45.81.232.18) und in Plesk beim Datenbank-Benutzer Fernzugriff erlauben." ;; esac
        MIG_FROM=$h
    fi
    ok "Plesk-Datenbank aus data/config.php: $MIG_SRC_USER@$MIG_FROM:$MIG_SRC_PORT/$MIG_SRC_DB"
}
cmd_migrate() {
    [ -n "$MIG_DB$MIG_FROM$MIG_FILES" ] || die "Angeben: --db=/root/export.zip und/oder --files=/root/dateien.zip (Hilfe: --help)"
    [ -z "$MIG_FILES" ] || [ -f "$MIG_FILES" ] || die "Datei-Archiv nicht gefunden: $MIG_FILES"
    if [ ! -f "$CONF" ] || [ "${ROLE:-}" != alles ] || [ ! -d "$WEB_DIR/.git" ]; then
        step "Webseite auf diesem Server einrichten (Rolle „alles“)"
        if [ -f "$CONF" ]; then sed -i "s/^ROLE=.*/ROLE='alles'/" "$CONF"; grep -q '^ROLE=' "$CONF" || echo "ROLE='alles'" >> "$CONF"; fi
        local yes=(); [ "$YES" = 1 ] && yes=(--yes)
        ROLE=alles DB_ENGINE=mariadb bash "$0" install "${yes[@]}" --no-tls || warn "Einrichtung meldet offene Punkte (z. B. Bot/HypeRate noch ohne Schlüssel) – Umzug der Webseite geht weiter."
        load_conf; [ "${ROLE:-}" = alles ] && [ -d "${WEB_DIR:-/var/www/ghostnode}/.git" ] || die "Die Webseite wurde nicht eingerichtet – Ausgabe oben prüfen."   # Zertifikate erst nach der DNS-Umstellung (certs)
        exec bash "$0" migrate "${ARGS[@]}"
    fi
    [ "$DB_ENGINE" = mariadb ] || die "Die Webseite hier nutzt SQLite – für den MySQL-Umzug DB_ENGINE='mariadb' in $CONF setzen und „install“ erneut ausführen."
    command -v python3 >/dev/null || apt-get install -y -qq python3 >/dev/null
    local ts work sql cfg="$WEB_DIR/data/config.php" pre safety
    ts=$(date +%Y%m%d-%H%M%S); work=$(mktemp -d /root/ghostnode-umzug.XXXXXX); chmod 700 "$work"; sql="$work/datenbank.sql"
    step "Datenbank-Export lesen"
    if [ -z "$MIG_DB" ] && { [ -z "$MIG_SRC_DB" ] || [ -z "$MIG_SRC_USER" ]; }; then mig_src_from_archive; fi   # direkt von der Plesk-MySQL
    mig_sql "$sql"
    [ -s "$sql" ] || die "Der Export ist leer."
    pre=$(grep -m1 -oE 'CREATE TABLE (IF NOT EXISTS )?`[A-Za-z0-9_]*users`' "$sql" | sed -E 's/.*`([A-Za-z0-9_]*)users`/\1/' || true)
    grep -m1 -E 'CREATE TABLE (IF NOT EXISTS )?`[A-Za-z0-9_]*users`' "$sql" >/dev/null || die "Das sieht nicht nach der GhostNode-Datenbank aus (keine Tabelle …users)."
    ok "$(grep -c '^CREATE TABLE' "$sql" || true) Tabellen, Präfix „${pre:-–}“, $(du -h "$sql" | cut -f1)"
    if [ -n "$MIG_FROM" ]; then mkdir -p /var/backups/ghostnode; gzip -c "$sql" > "/var/backups/ghostnode/alte-mysql-$ts.sql.gz"; chmod 600 "/var/backups/ghostnode/alte-mysql-$ts.sql.gz"; ok "Kopie der alten Datenbank: /var/backups/ghostnode/alte-mysql-$ts.sql.gz"; fi
    sed -i -E 's/DEFINER=`[^`]*`@`[^`]*`//g; s/^SET @@GLOBAL\.GTID_PURGED.*$//; /^\/\*M!999999/d' "$sql"   # Plesk-Benutzer gibt es hier nicht; MariaDB-Sandbox-Zeile
    step "Sicherung vor dem Umzug"
    mkdir -p /var/backups/ghostnode; safety=/var/backups/ghostnode/vor-umzug-$ts
    mkdir -p "$safety"; chmod 700 "$safety"
    mysqldump --single-transaction "$DB_NAME" > "$safety/datenbank.sql"
    tar -czf "$safety/data.tar.gz" --exclude=data/idcheck --exclude=data/albums/r --exclude=data/albums/t --exclude=data/cache --exclude=data/medien-box --exclude=data/video-dl -C "$WEB_DIR" data $( [ -d "$WEB_DIR/uploads" ] && echo uploads ) 2>/dev/null || true
    ok "$safety"
    if declare -F kdl_rueckspielung >/dev/null; then kdl_rueckspielung || true; fi   # andere Datenbank: Freigabe der Dienste-Löschung weg
    step "Datenbank übernehmen"
    svc stop apache2 >/dev/null 2>&1 || true   # kurz Wartung: nginx zeigt 502, nichts schreibt dazwischen
    mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost'; FLUSH PRIVILEGES;"
    if ! mysql --protocol=socket -uroot --default-character-set=utf8mb4 "$DB_NAME" < "$sql" 2>"$work/import.err"; then
        warn "Import fehlgeschlagen: $(tail -1 "$work/import.err") – stelle den vorherigen Stand wieder her."
        mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        mysql --protocol=socket -uroot "$DB_NAME" < "$safety/datenbank.sql"; svc start apache2 || true
        die "Umzug abgebrochen, alter Stand wiederhergestellt. Export prüfen (vollständig? richtige Datenbank?)."
    fi
    ok "$(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'") Tabellen importiert"
    if [ -f "$cfg" ] && ! grep -q '"driver": *"mysql"' "$cfg"; then cp -a "$cfg" "$cfg.sqlite-$ts"; fi
    write_db_cfg "${pre:-gn_}"; ok "Webseite nutzt MariaDB („$DB_NAME“, Präfix „${pre:-gn_}“)"
    if [ -n "$MIG_FILES" ]; then
        step "Dateien übernehmen (data/, uploads/)"
        local x="$work/dateien" d u
        mkdir -p "$x"; mig_extract "$MIG_FILES" "$x"
        d=$(find "$x" -maxdepth 4 -type d -name data \( -exec test -d '{}/keys' \; -o -exec test -d '{}/json' \; -o -exec test -d '{}/db' \; \) -print | head -1)
        u=$(find "$x" -maxdepth 4 -type d -name uploads -print | head -1)
        [ -z "$d" ] && [ -n "$(find "$x" -maxdepth 1 -mindepth 1 -name keys -o -maxdepth 1 -mindepth 1 -name json)" ] && d=$x   # Archiv enthält direkt den Inhalt von data/
        [ -n "$d$u" ] || die "Im Archiv weder data/ noch uploads/ gefunden."
        if [ -n "$d" ]; then
            rm -f "$d/config.php"   # Datenbank-Zugang dieses Servers behalten
            cp -a "$d/." "$WEB_DIR/data/"; ok "data/ übernommen (Schlüssel: $(ls "$d"/keys/.*_key_*.php 2>/dev/null | wc -l))"
            [ -d "$d/keys" ] || warn "Keine Schlüssel (data/keys) im Archiv – verschlüsselte Einstellungen (z. B. Discord-Secret) müssen neu eingetragen werden."
        fi
        if [ -n "$u" ]; then mkdir -p "$WEB_DIR/uploads"; cp -a "$u/." "$WEB_DIR/uploads/"; ok "uploads/ übernommen ($(find "$u" -type f | wc -l) Dateien)"; fi
        chown -R "$APP_USER:$APP_USER" "$WEB_DIR/data" "$WEB_DIR/uploads" 2>/dev/null || true
        chmod 600 "$cfg"
    elif [ -z "${MIG_DB_ONLY:-}" ]; then
        warn "Ohne --files: Schlüssel, JSON-Daten und Bilder aus Plesk fehlen (data/, uploads/) – später mit „migrate --db=… --files=…“ nachholen."
    fi
    svc start apache2
    rm -rf "$work"
    bk_nachloeschen || warn "Lösch-Protokoll nicht angewendet – bitte: ghostnode backup nachloeschen"   # Art. 17: nichts Gelöschtes zurückbringen
    step "Ergebnis"
    local c; c=$(http_code "$DOMAIN" "/")
    [[ "$c" =~ ^(200|301|302)$ ]] && ok "Webseite antwortet ($c)" || fail "Webseite antwortet mit $c – Log: /var/log/apache2/ghostnode-error.log"
    echo
    echo "  ${c_b}Nächste Schritte:${c_0}"
    echo "   1. Anmelden testen:  in /etc/hosts deines PCs „$(public_ip) $DOMAIN www.$DOMAIN“ eintragen und https://$DOMAIN öffnen (oder erst nach DNS)."
    echo "   2. DNS: A-Einträge für $DOMAIN und www.$DOMAIN auf $(public_ip) (CNAMEs auf Plesk löschen)."
    echo "   3. Zertifikat:  bash $0 certs"
    echo "   4. Plesk erst abschalten, wenn alles läuft. Sicherung vom Stand vorher: $safety"
}
# <<< gn-migrate
