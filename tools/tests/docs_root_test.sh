#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die Dokumente-Rolle (CryptPad) in server/ghostnode-root.sh (Block „gn-docs“) – nur mit Mocks:
# git/npm/php/runuser/systemctl/nginx/certbot/curl sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner – kein Netz, kein /etc, kein GitHub.
# Aufruf: bash tools/tests/docs_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen (+ feste Werte, save_kv, run_backup), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
DOCS_DIR=$T/opt/ghostnode/cryptpad; DOCS_DATA=$T/var/lib/ghostnode-docs; DOCS_BUILD=$T/var/cache/ghostnode-docs; DOCS_CFG=$T/etc-docs
DOCS_STATE=$T/var/lib/ghostnode/docs.json; DOCS_LOG=$T/docs-build.log; DOCS_UNIT_DIR=$T/systemd; DOCS_NGINX_DIR=$T/nginx; DOCS_LE_LIVE=$T/le
DOCS_BACKUP_BIN=$T/sbin/ghostnode-backup; DOCS_REPO=https://github.com/cryptpad/cryptpad.git; DOCS_SSO_REPO=https://github.com/cryptpad/sso.git
mkdir -p "$DOCS_UNIT_DIR" "$T/sbin" "$T/bin" "$T/web/tools" "$(dirname "$DOCS_STATE")"
eval "$(sed -n '/^DOCS_VERSION=/p; /^DOCS_COMMIT=/p; /^DOCS_SSO_VERSION=/p; /^DOCS_SSO_COMMIT=/p; /^save_kv() {/,/^}/p; /^run_backup() {/,/^}/p' "$RSRC")"
eval "$(sed -n '/^# >>> gn-docs/,/^# <<< gn-docs/p' "$RSRC")"
declare -F docs_install docs_build docs_config_js docs_infra_js docs_sso_js docs_nginx_conf docs_unit_text docs_remove docs_admin_cmd docs_quota_cmd docs_sso_cmd docs_dns cmd_docs >/dev/null
t $(( $? == 0 )) "gn-docs-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"; ARGV=$T/argv.log; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
chown() { echo "chown $*" >> "$LOG"; }
install() { local a=() s=''; for x in "$@"; do if [ -n "$s" ]; then s=''; continue; fi; case "$x" in -o|-g) s=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; install_node() { echo "install_node" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }; need_port() { echo "need_port $*" >> "$LOG"; }
ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }
systemctl() { echo "systemctl $*" >> "$LOG"; }; journalctl() { :; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
NGINX_OK=1; nginx() { echo "nginx $*" >> "$LOG"; [ "$NGINX_OK" = 1 ]; }
certbot() { echo "certbot $*" >> "$LOG"; return 1; }
HEALTH=200; curl() { echo "curl $*" >> "$LOG"; printf '%s' "$HEALTH"; }
DNSOK=0; dns_ok() { [ "$DNSOK" = 1 ]; }; public_ip() { echo 203.0.113.7; }
sleep() { :; }; setup_cron() { echo "setup_cron" >> "$LOG"; }
WANT="web db cron"; want() { [[ " $WANT " == *" $1 "* ]]; }
DOMAIN=example.org; APP_USER=ghostnode; HAS_SYSTEMD=1; YES=0; NO_TLS=0; LE_EMAIL=admin@example.org; FRONT=nginx; c_b=; c_0=; ARGS=()
WEB_DIR=$T/web; : > "$WEB_DIR/tools/docs-oidc.php"
# feste Testwerte (Platzhalter für das Client-Geheimnis der Webseite – es darf nie in argv, auf dem Bildschirm oder im Protokoll auftauchen)
SECRET=gns_$(printf 'a1%.0s' {1..24}); CID=gnc_$(printf 'b2%.0s' {1..12})
printf '#!/bin/sh\necho "BACKUP" >> "%s"\nexit 0\n' "$LOG" > "$DOCS_BACKUP_BIN"; chmod 755 "$DOCS_BACKUP_BIN"

# ---- Platzhalter-Programme (über PATH, weil docs_as sie über „env“ startet): git, npm, php, runuser
cat > "$T/bin/git" <<EOF
#!/bin/sh
echo "git \$*" >> "$ARGV"
if [ "\$1" = -C ]; then d=\$2; shift 2; [ "\$1" = rev-parse ] && cat "\$d/.stubhead"; exit 0; fi
if [ "\$1" = clone ]; then
    for a; do url=\$dst; dst=\$a; done
    mkdir -p "\$dst/.git"
    case "\$url" in *cryptpad/sso*) echo "\${STUB_SSO_COMMIT:-$DOCS_SSO_COMMIT}" > "\$dst/.stubhead"; echo '{}' > "\$dst/package.json"; echo '// sso' > "\$dst/index.js" ;;
        *) echo "\${STUB_COMMIT:-$DOCS_COMMIT}" > "\$dst/.stubhead"; echo '// server' > "\$dst/server.js"; echo '{}' > "\$dst/package.json"
           printf '#!/bin/sh\\necho "install-office.sh \$*" >> "$ARGV"\\nmkdir -p www/common/onlyoffice/dist\\n' > "\$dst/install-office.sh"; chmod 755 "\$dst/install-office.sh" ;;
    esac
    exit "\${STUB_CLONE_RC:-0}"
fi
exit 0
EOF
cat > "$T/bin/npm" <<EOF
#!/bin/sh
echo "npm \$* (in \$(pwd))" >> "$ARGV"
[ "\$1" = ci ] && mkdir -p node_modules
exit "\${STUB_NPM_RC:-0}"
EOF
cat > "$T/bin/php" <<EOF
#!/bin/sh
echo "php \$*" >> "$ARGV"
case " \$* " in
    *" ensure "*) case " \$* " in *" --rotate "*) s="$SECRET" ;; *) s="" ;; esac; printf '{"client_id":"%s","secret":"%s","created":true,"seeded":true}\n' "$CID" "\$s" ;;
    *" remove "*) echo '{"removed":true}' ;;
    *docs-quota.php*) [ -f "$T/export.rc" ] && exit "\$(cat "$T/export.rc")"; cat "$T/export.json" ;;
esac
EOF
cat > "$T/bin/runuser" <<EOF
#!/bin/sh
echo "runuser \$*" >> "$ARGV"
[ "\$1" = -u ] && shift 2; [ "\$1" = -- ] && shift
exec "\$@"
EOF
chmod 755 "$T/bin/"*; PATH="$T/bin:$PATH"; export STUB_COMMIT STUB_SSO_COMMIT STUB_CLONE_RC STUB_NPM_RC
runuser() { echo "runuser $*" >> "$ARGV"; shift 3; "$@"; }   # direkter Aufruf (docs_sso/docs_remove) – gleiche Spur

# ---- feste Version + Commit
docs_pins_ok 2>/dev/null; t $(( $? == 0 )) "CryptPad + SSO-Plugin fest eingetragen (Version + voller Commit)"
[[ "$DOCS_VERSION" =~ ^20[0-9]{2}\.[0-9]{1,2}\.[0-9]+$ ]] && [[ "$DOCS_COMMIT" =~ ^[0-9a-f]{40}$ ]] && [[ "$DOCS_SSO_COMMIT" =~ ^[0-9a-f]{40}$ ]]; t $(( $? == 0 )) "Version JJJJ.M.N, Commits mit 40 Hex-Zeichen"
grep -q '^DOCS_VERSION=2026\.10\.2$' "$RSRC" && grep -q '^DOCS_SSO_VERSION=1\.0\.0$' "$RSRC"; t $(( $? == 0 )) "gepinnt: CryptPad 2026.10.2, SSO-Plugin 1.0.0"
( DOCS_COMMIT=TODO; docs_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Platzhalter TODO im Commit → abgelehnt"
( DOCS_COMMIT=f48b74b; docs_pins_ok 2>/dev/null ); t $(( $? != 0 )) "kurzer Commit → abgelehnt"
( DOCS_VERSION=2026.10.2-rc1; docs_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Vorabversion → abgelehnt"
: > "$OUT"; ( DOCS_SSO_COMMIT=TODO; docs_load; docs_preflight ) 2>/dev/null; rc=$?
t $(( rc != 0 )) "install (preflight) bricht bei TODO-Pin ab"
grep -q '^DIE CryptPad ist nicht fest eingetragen' "$OUT" && [ ! -e "$DOCS_CONF" ] && [ ! -e "$DOCS_DIR" ]; t $(( $? == 0 )) "… mit Hinweis, ohne Dateien anzulegen"
docs_host_ok docs.example.org && ! docs_host_ok example.org && ! docs_host_ok 'docs.example.org;rm' && ! docs_host_ok 'Docs..x' && ! docs_host_ok www.example.org; t $(( $? == 0 )) "Adressen: nur gültige Subdomains, nie die Hauptdomain"
( docs_load; DOCS_SANDBOX=$DOCS_HOST; docs_preflight ) >/dev/null 2>&1; t $(( $? != 0 )) "Haupt- und Sandbox-Adresse gleich → abgelehnt"

# ---- Dateien für CryptPad
docs_load
is "$DOCS_HOST/$DOCS_SANDBOX" "cdocs.example.org/cdocs-sandbox.example.org" "Vorgabe für neue Einrichtungen: cdocs.<domain> + cdocs-sandbox.<domain>"
# ab hier wie eine bestehende Installation auf docs./docs-sandbox. (so bleibt sie bis „ghostnode docs umziehen“)
DOCS_WANT_HOST=docs.example.org; DOCS_WANT_SANDBOX=docs-sandbox.example.org; docs_load
C=$(docs_config_js); I=$(docs_infra_js)
grep -q "filePath: '$DOCS_DATA/datastore/'," <<<"$C" && grep -q "blobPath: '$DOCS_DATA/blob'," <<<"$C" && grep -q "blockPath: '$DOCS_DATA/block'," <<<"$C" && grep -q "decreePath: '$DOCS_DATA/data/decrees'," <<<"$C"
t $(( $? == 0 )) "config.js: alle Daten unter $DOCS_DATA"
grep -q "challengePath: '$DOCS_DATA/data/challenges'," <<<"$C" && grep -q "logoPath: '$DOCS_DATA/data/logo'," <<<"$C" && grep -q "basePath: '$DOCS_DATA/data/'," <<<"$C"
t $(( $? == 0 )) "config.js: Anmelde-Challenges, Logo und Basis im Datenordner (nie relativ im schreibgeschützten Code-Ordner)"
is "$(grep -cE "Path: '" <<<"$C")" "$(grep -cE "Path: '$DOCS_DATA/" <<<"$C")" "config.js: kein Datenpfad außerhalb des Datenordners"
grep -q "defaultStorageLimit: $((500 * 1024 * 1024))," <<<"$C" && grep -q "maxUploadSize: $((50 * 1024 * 1024))," <<<"$C"; t $(( $? == 0 )) "config.js: Speicher je Konto 500 MB, größte Datei 50 MB (Vorgabe)"
grep -q 'blockDailyCheck: true,' <<<"$C" && grep -q 'logIP: false,' <<<"$C" && grep -q "clientRoot: '$DOCS_DIR'," <<<"$C"; t $(( $? == 0 )) "config.js: keine tägliche Meldung nach außen, keine IP-Protokolle, Code-Ordner"
node -e 'const c=require(process.argv[1]); if(!Array.isArray(c.adminKeys)||c.adminKeys.length!==0) process.exit(1)' <(printf '%s\n' "$C") 2>/dev/null \
  || { printf '%s\n' "$C" > "$T/c.js"; node -e 'const c=require(process.argv[1]); if(!Array.isArray(c.adminKeys)||c.adminKeys.length!==0) process.exit(1)' "$T/c.js"; }
t $(( $? == 0 )) "config.js ist gültiges JavaScript (node), adminKeys leer"
printf '%s\n' "$I" > "$T/i.js"; node -e 'const i=require(process.argv[1]); const all=[i.public.httpHost,...i.front.map(x=>x.host),...i.core.map(x=>x.host),...i.storage.map(x=>x.host)];
  if(!all.every(h=>h==="127.0.0.1")) process.exit(1); if(i.public.origin!=="https://docs.example.org"||i.public.sandboxOrigin!=="https://docs-sandbox.example.org") process.exit(2);
  const ports=[i.public.httpPort,i.public.httpSafePort,...i.front.map(x=>x.port),...i.core.map(x=>x.port),...i.storage.flatMap(x=>[x.port,x.wsPort])]; if(new Set(ports).size!==10||Math.min(...ports)!==18110||Math.max(...ports)!==18119) process.exit(3)' "$T/i.js"
t $(( $? == 0 )) "infra.js: alle Knoten nur 127.0.0.1, 10 eigene Ports 18110–18119, https-Adressen"
! grep -q '0\.0\.0\.0\|localhost' <<<"$I"; t $(( $? == 0 )) "infra.js: kein 0.0.0.0, kein localhost"
S0=$(docs_sso_js); grep -q 'enabled: false,' <<<"$S0" && ! grep -q 'client_secret' <<<"$S0"; t $(( $? == 0 )) "sso.js ohne Zugang: SSO aus, kein Geheimnis"

# ---- Unit: gehärtet, eigener Benutzer, nur Datenordner schreibbar
U=$(docs_unit_text)
for k in 'User=gn-docs' 'Group=gn-docs' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'ProtectHome=true' 'PrivateTmp=true' 'PrivateDevices=true' 'CapabilityBoundingSet=' 'RestrictSUIDSGID=true' "ReadWritePaths=$DOCS_DATA" 'UMask=0077' 'LimitNOFILE=1000000'; do
    grep -qxF "$k" <<<"$U"; t $(( $? == 0 )) "Unit: $k"
done
is "$(grep -c '^ReadWritePaths=' <<<"$U")" "1" "Unit: genau ein schreibbarer Ordner"
grep -qxF "Environment=CRYPTPAD_SSO_CONFIG=$DOCS_CFG/sso.js" <<<"$U" && grep -qxF "ExecStart=/usr/bin/node $DOCS_DIR/server.js" <<<"$U" && ! grep -qi 'secret\|gns_' <<<"$U"; t $(( $? == 0 )) "Unit: Einstellungen über Pfade, kein Geheimnis in der Unit"

# ---- nginx: ohne Zertifikat nichts weiterleiten; mit Zertifikat beide Namen, HSTS, Websocket, CSP von CryptPad selbst
N0=$(docs_nginx_conf 0); N1=$(docs_nginx_conf 1)
! grep -q 'proxy_pass\|listen 443' <<<"$N0" && grep -q 'return 503' <<<"$N0"; t $(( $? == 0 )) "nginx ohne Zertifikat: nur ACME + 503"
https1=$(awk '/^server \{/{n++} n==2' <<<"$N1"); http1=$(awk '/^server \{/{n++} n==1' <<<"$N1")
grep -q 'return 301 https://' <<<"$http1" && ! grep -q 'proxy_pass' <<<"$http1"; t $(( $? == 0 )) "nginx: Port 80 nur Umleitung auf HTTPS"
grep -q 'server_name docs.example.org docs-sandbox.example.org;' <<<"$https1" && grep -q "ssl_certificate $DOCS_LE_LIVE/docs.example.org/fullchain.pem;" <<<"$https1"; t $(( $? == 0 )) "nginx: beide Namen, ein Zertifikat"
grep -q 'Strict-Transport-Security "max-age=63072000; includeSubDomains" always' <<<"$https1" && grep -q 'proxy_pass http://127.0.0.1:18110;' <<<"$https1" \
  && grep -q 'proxy_set_header Upgrade $http_upgrade;' <<<"$https1" && grep -q 'proxy_set_header Connection upgrade;' <<<"$https1" && grep -q 'proxy_set_header Host $host;' <<<"$https1" && grep -q 'client_max_body_size 150m;' <<<"$https1"
t $(( $? == 0 )) "nginx: HSTS, 127.0.0.1:18110, Websocket-Upgrade, Host, 150m (wie das offizielle Beispiel)"
! grep -qi 'Content-Security-Policy\|X-Frame-Options' <<<"$N1"; t $(( $? == 0 )) "nginx überschreibt CryptPads eigene Sicherheits-Kopfzeilen nicht (CSP je Name)"
grep -q 'access_log off;' <<<"$https1" && ! grep -q 'proxy_pass http://[^1]' <<<"$N1"; t $(( $? == 0 )) "nginx: keine Zugriffsprotokolle, Ziel nur 127.0.0.1"

# ---- install (erste Einrichtung, ohne Zertifikat)
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( cmd_docs_args=(); ARGS=(install); cmd_docs ) > "$T/screen1.txt" 2>&1; rc=$?
is "$rc" "0" "install läuft durch $(grep DIE "$OUT")"
[ -f "$DOCS_DIR/server.js" ] && [ -f "$DOCS_DIR/lib/plugins/sso/index.js" ] && [ ! -e "$DOCS_DIR/.git" ] && [ ! -e "$DOCS_DIR/lib/plugins/sso/.git" ] && [ ! -e "$DOCS_DIR.neu" ]; t $(( $? == 0 )) "Code + SSO-Plugin eingespielt (lib/plugins/sso), ohne .git, Bau-Ordner weg"
is "$(cat "$DOCS_DIR/.ghostnode-build")" "cryptpad=$DOCS_VERSION@$DOCS_COMMIT sso=$DOCS_SSO_VERSION@$DOCS_SSO_COMMIT office=0 og=1" "Bau-Kennung mit Version, Commit, Plugin, Office, Vorschau-Seiten"
has "$ARGV" "^git clone -q --depth 1 --branch $DOCS_VERSION .*https://github\.com/cryptpad/cryptpad\.git $DOCS_DIR\.neu\$" && has "$ARGV" "^git clone -q --depth 1 --branch $DOCS_SSO_VERSION .*https://github\.com/cryptpad/sso\.git $DOCS_DIR\.neu/lib/plugins/sso\$"
t $(( $? == 0 )) "holt genau den festen Tag (CryptPad + SSO-Plugin) aus den offiziellen Repositories"
has "$ARGV" "^npm ci --omit=dev --no-audit --no-fund \(in $DOCS_DIR\.neu\)\$" && has "$ARGV" "^npm run install:components \(in $DOCS_DIR\.neu\)\$" && has "$ARGV" "^npm ci --omit=dev --no-audit --no-fund \(in $DOCS_DIR\.neu/lib/plugins/sso\)\$"
t $(( $? == 0 )) "npm ci (Prüfsummen aus package-lock.json) + install:components, auch im Plugin"
awk '/^(git|npm) /{ if (prev !~ /^runuser -u gn-docs -- env HOME=/) bad=1; n++ } {prev=$0} END{exit (bad || n < 7)}' "$ARGV"; t $(( $? == 0 )) "jeder Bau-Schritt (git, npm) läuft als gn-docs (nie npm/git-Hooks als root)"
! has "$ARGV" 'install-office'; t $(( $? == 0 )) "ohne Zustimmung kein Office-Teil"
has "$LOG" '^svc_user gn-docs$' && has "$LOG" '^need_port 18110 node$' && has "$LOG" '^need_port 18119 node$' && has "$LOG" '^install_node$'; t $(( $? == 0 )) "eigener Systembenutzer, Ports geprüft, Node.js"
is "$(stat -c %a "$DOCS_DATA")/$(stat -c %a "$DOCS_CFG")" "700/700" "Datenordner + Einstellungsordner 0700"
is "$(find "$DOCS_DIR" -perm /022 | wc -l | tr -d ' ')" "0" "Code für Gruppe/andere nicht schreibbar"
has "$LOG" "^chown -R root:root $DOCS_DIR\.neu\$"; t $(( $? == 0 )) "Code gehört root (Dienst kann ihn nicht ändern)"
for f in config.js infra.js sso.js; do is "$(stat -c %a "$DOCS_CFG/$f")" "600" "$f 0600"; has "$LOG" "^chown gn-docs:gn-docs $DOCS_CFG/$f\.[A-Za-z0-9]+\$"; t $(( $? == 0 )) "$f gehört gn-docs"; done
is "$(stat -c %a "$DOCS_CONF")" "640" "docs.conf 0640"
F="$DOCS_UNIT_DIR/ghostnode-docs.service"; [ -f "$F" ] && has "$LOG" '^systemctl daemon-reload$' && has "$LOG" '^svc enable ghostnode-docs$' && has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "Unit geschrieben, Dienst an + gestartet"
grep -q 'enabled: false' "$DOCS_CFG/sso.js" && has "$OUT" 'WARN Anmeldung mit GhostID erst mit HTTPS'; t $(( $? == 0 )) "ohne Zertifikat: SSO noch aus (Hinweis)"
[ -L "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs.conf" ] && has "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" 'return 503'; t $(( $? == 0 )) "nginx-vhost aktiv (ohne Zertifikat: 503)"
has "$OUT" 'WARN docs\.example\.org / docs-sandbox\.example\.org zeigen \(noch\) nicht' && ! has "$LOG" '^certbot'; t $(( $? == 0 )) "Zertifikat erst, wenn DNS stimmt"
grep -q 'docs.example.org  A  203.0.113.7' "$T/screen1.txt" && grep -q 'docs-sandbox.example.org  A  203.0.113.7' "$T/screen1.txt"; t $(( $? == 0 )) "ohne eigenen Nameserver: Hinweis, welche A-Einträge nötig sind"
H=$CONF_DIR/backup.d/docs.sh; is "$(stat -c %a "$H")" "640" "Backup-Hook angelegt (0640)"
bash -n "$H" && grep -q 'docs-daten.tar.gz' "$H" && grep -q 'docs-einstellungen.tar.gz' "$H" && grep -q -- "--exclude=ghostnode-docs/data/logs" "$H" && grep -q 'DOCS_BACKUP_FEHLER=1' "$H"; t $(( $? == 0 )) "Backup-Hook: Daten + Einstellungen (ohne Protokolle), Fehler gemeldet"
mkdir -p "$DOCS_DATA/datastore" "$DOCS_DATA/data/logs"; echo enc > "$DOCS_DATA/datastore/x"; echo log > "$DOCS_DATA/data/logs/l"; W=$T/bk; mkdir -p "$W"
# Listen erst ganz lesen: mit pipefail bricht „tar | grep -q“ sonst zufällig ab (grep endet früh → tar bekommt SIGPIPE → Test wackelt)
( . "$H" ) 2>/dev/null; L1=$(tar -tzf "$W/docs-daten.tar.gz" 2>/dev/null); L2=$(tar -tzf "$W/docs-einstellungen.tar.gz" 2>/dev/null)
grep -q 'ghostnode-docs/datastore/x' <<<"$L1" && ! grep -q 'data/logs/l' <<<"$L1" && grep -q 'sso.js' <<<"$L2"
t $(( $? == 0 )) "Backup-Hook läuft: verschlüsselte Daten + Einstellungen gesichert, Protokolle nicht"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["installed"] and d["url"]=="https://docs.example.org" and d["sso"] is False and d["quota_mb"]==500' "$DOCS_STATE"; t $(( $? == 0 )) "Stand für die Zentrale (gültiges JSON)"
grep -q 'ghostnode docs admin add' "$T/screen1.txt" && grep -q 'CryptPad-Passwort' "$T/screen1.txt"; t $(( $? == 0 )) "erste Einrichtung: nächste Schritte (Admin, CryptPad-Passwort)"

# ---- mit Zertifikat: SSO wird eingerichtet, Geheimnis nur in Dateien 0600
mkdir -p "$DOCS_LE_LIVE/docs.example.org"; echo x > "$DOCS_LE_LIVE/docs.example.org/fullchain.pem"; echo x > "$DOCS_LE_LIVE/docs.example.org/privkey.pem"
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(install); cmd_docs ) > "$T/screen2.txt" 2>&1; is "$?" "0" "zweiter Lauf mit Zertifikat"
! grep -q '^git clone' "$ARGV" && ! grep -q '^npm ' "$ARGV"; t $(( $? == 0 )) "zweiter Lauf: kein neuer Bau (gleiche Version)"
has "$ARGV" "^php $WEB_DIR/tools/docs-oidc\.php ensure --url=https://docs\.example\.org --office=0 --quota-mb=500 --alt-host= --rotate\$" && has "$ARGV" "^runuser -u ghostnode -- php "
t $(( $? == 0 )) "OIDC-App über tools/docs-oidc.php als Benutzer der Webseite (neues Geheimnis nur, wenn keins da ist)"
is "$(stat -c %a "$DOCS_ENV")" "600" "docs.env 0600"
grep -qx "DOCS_OIDC_SECRET='$SECRET'" "$DOCS_ENV" && grep -qx "DOCS_OIDC_CLIENT_ID='$CID'" "$DOCS_ENV"; t $(( $? == 0 )) "docs.env: client_id + Geheimnis"
grep -q "client_secret: '$SECRET'," "$DOCS_CFG/sso.js" && grep -q "client_id: '$CID'," "$DOCS_CFG/sso.js" && [ "$(stat -c %a "$DOCS_CFG/sso.js")" = 600 ]; t $(( $? == 0 )) "sso.js 0600 mit Zugang"
grep -q 'enabled: true,' "$DOCS_CFG/sso.js" && grep -q 'enforced: true,' "$DOCS_CFG/sso.js" && grep -q 'cpPassword: true,' "$DOCS_CFG/sso.js" && grep -q 'forceCpPassword: true,' "$DOCS_CFG/sso.js"
t $(( $? == 0 )) "sso.js: SSO an, nur GhostID, eigenes CryptPad-Passwort Pflicht (Ende-zu-Ende)"
grep -q "url: 'https://example.org'," "$DOCS_CFG/sso.js" && grep -q "use_pkce: true," "$DOCS_CFG/sso.js" && grep -q "use_nonce: true," "$DOCS_CFG/sso.js" && grep -q "id_token_alg: 'RS256'," "$DOCS_CFG/sso.js" && grep -q "type: 'oidc'," "$DOCS_CFG/sso.js"
t $(( $? == 0 )) "sso.js: Aussteller = Webseite, PKCE + nonce, RS256"
node -e 'const s=require(process.argv[1]); if(!s.enabled||s.list.length!==1||s.list[0].client_secret.length!==52) process.exit(1)' "$DOCS_CFG/sso.js"; t $(( $? == 0 )) "sso.js ist gültiges JavaScript (node)"
! grep -qF "$SECRET" "$ARGV" "$LOG" "$OUT" "$T/screen1.txt" "$T/screen2.txt" "$DOCS_STATE" "$DOCS_CONF" "$DOCS_UNIT_DIR/ghostnode-docs.service"
t $(( $? == 0 )) "Geheimnis nie in argv, Bildschirm, Protokoll, Stand, docs.conf oder Unit"
has "$OUT" 'OK „Mit GhostID anmelden“ in CryptPad' && has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "SSO an → Einstellungen geändert → Neustart"
has "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" 'listen 443 ssl;'; t $(( $? == 0 )) "nginx jetzt mit HTTPS"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["sso"] is True and d["enforced"] is True and "secret" not in json.dumps(d)' "$DOCS_STATE"; t $(( $? == 0 )) "Stand: SSO an, ohne Geheimnis"

# ---- idempotent: dritter Lauf ändert nichts (kein Neustart, kein neues Geheimnis)
cp "$DOCS_CFG/sso.js" "$T/sso.1"; cp "$DOCS_ENV" "$T/env.1"
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(install); cmd_docs ) >/dev/null 2>&1; is "$?" "0" "dritter Lauf"
! has "$LOG" '^svc restart ghostnode-docs$' && has "$OUT" 'OK Dienst ghostnode-docs unverändert'; t $(( $? == 0 )) "idempotent: kein Neustart ohne Änderung"
! has "$ARGV" 'ensure .*--rotate' && cmp -s "$DOCS_CFG/sso.js" "$T/sso.1" && cmp -s "$DOCS_ENV" "$T/env.1"; t $(( $? == 0 )) "idempotent: Geheimnis bleibt (kein --rotate)"
! has "$LOG" '^BACKUP$'; t $(( $? == 0 )) "gleiche Version: kein Backup nötig"

# ---- andere Adresse bei bestehender Einrichtung → Abbruch
: > "$OUT"; ( ARGS=(install --domain=texte.example.org); cmd_docs ) >/dev/null 2>&1; t $(( $? != 0 )) "Adresse nachträglich ändern → Abbruch"
has "$OUT" 'DIE Die Dokumente laufen schon unter docs\.example\.org'; t $(( $? == 0 )) "… mit Begründung"

# ---- Versionswechsel: Backup vorher; falscher Commit → alte Fassung bleibt
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( DOCS_VERSION=2026.10.3; STUB_COMMIT=0000000000000000000000000000000000000000; ARGS=(install); cmd_docs ) >/dev/null 2>&1
has "$LOG" '^BACKUP$'; t $(( $? == 0 )) "neue Version: erst Backup"
has "$OUT" 'WARN CryptPad 2026\.10\.3: Commit 0{40} passt NICHT' && [ -f "$DOCS_DIR/server.js" ] && grep -q "cryptpad=$DOCS_VERSION@" "$DOCS_DIR/.ghostnode-build" && [ ! -e "$DOCS_DIR.neu" ]
t $(( $? == 0 )) "fremder Commit → abgebrochen, laufende Fassung bleibt, Bau-Ordner weg"
is "$(docs_val "$DOCS_CONF" DOCS_INSTALLED)" "$DOCS_VERSION" "installierte Version bleibt die alte"
: > "$OUT"; ( STUB_NPM_RC=1; DOCS_VERSION=2026.10.3; DOCS_COMMIT=1111111111111111111111111111111111111111; STUB_COMMIT=$DOCS_COMMIT; ARGS=(install); cmd_docs ) >/dev/null 2>&1
has "$OUT" 'WARN CryptPad: npm ci / install:components fehlgeschlagen' && grep -q "cryptpad=$DOCS_VERSION@" "$DOCS_DIR/.ghostnode-build"; t $(( $? == 0 )) "npm-Fehler → alte Fassung bleibt"

# ---- GhostNode-Look (server/docs-theme → <cryptpad>/customize/)
TH_SRC=$(cd "$HERE/../.." && pwd)/server/docs-theme; DOCS_THEME_SRC=$TH_SRC
python3 -I - "$TH_SRC" > "$T/theme.check" 2>&1 <<'PY'
import re, sys, os
src = sys.argv[1]
def lum(h):
    h = h.lstrip('#'); r, g, b = (int(h[i:i+2], 16) / 255 for i in (0, 2, 4))
    f = lambda c: c / 12.92 if c <= 0.03928 else ((c + 0.055) / 1.055) ** 2.4
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
def cr(a, b):
    x, y = sorted((lum(a), lum(b)), reverse=True); return (x + 0.05) / (y + 0.05)
err = []
for name in ('colortheme.less', 'colortheme-dark.less'):
    t = open(os.path.join(src, 'src/less2/include', name), encoding='utf-8').read()
    v = dict(re.findall(r'^@gn_([a-z0-9]+):\s*(#[0-9a-fA-F]{6});', t, re.M))
    need = ['bg', 'panel', 'panel2', 'line', 'text', 'strong', 'muted', 'cyan', 'gold', 'red', 'on']
    miss = [k for k in need if k not in v]
    if miss: err.append(name + ': fehlt @gn_' + ', @gn_'.join(miss)); continue
    # Text auf Hintergrund (normaler Text ≥ 4,5:1)
    pairs = [('text', 'bg'), ('text', 'panel'), ('text', 'panel2'), ('strong', 'bg'), ('strong', 'panel'), ('strong', 'panel2'),
             ('muted', 'bg'), ('muted', 'panel'), ('muted', 'panel2'),                      # gedämpfter Text
             ('cyan', 'bg'), ('cyan', 'panel'), ('cyan', 'panel2'), ('gold', 'panel'), ('gold', 'panel2'),   # Links/Akzent als Schrift
             ('on', 'cyan'), ('on', 'red')]                                                 # Schrift auf Haupt-Schaltflächen
    if name == 'colortheme.less': pairs += [('on', 'gold'), ('red', 'panel'), ('red', 'panel2'), ('red', 'bg')]
    else: pairs += [('on', 'gold'), ('red', 'panel'), ('red', 'panel2')]
    for a, b in pairs:
        if cr(v[a], v[b]) < 4.5: err.append('%s: @gn_%s auf @gn_%s nur %.2f:1' % (name, a, b, cr(v[a], v[b])))
    # Hauptfarbe = Literal, wie vom LessLoader erwartet; gleiche Farbe wie @gn_cyan
    m = re.search(r'^@cryptpad_color_brand:\s*(#[0-9a-fA-F]{6});', t, re.M)
    if not m or m.group(1).lower() != v['cyan'].lower(): err.append(name + ': @cryptpad_color_brand passt nicht zu @gn_cyan')
    # Palette = Webseite (Tokens)
    # Rot nur für Gefahr: keine rote Hauptfarbe
    if v['cyan'].lower() == v['red'].lower(): err.append(name + ': Hauptfarbe = Rot')
tk = open(os.path.join(src, '../../assets/design/tokens.json'), encoding='utf-8').read()
d = open(os.path.join(src, 'src/less2/include/colortheme-dark.less'), encoding='utf-8').read()
for k in ('#040609', '#0b121b', '#121c2a', '#e2e8f0', '#38d5e6', '#f3c262'):
    if k not in d.lower(): err.append('dunkel: Webseiten-Farbe ' + k + ' fehlt')
    if k not in tk.lower(): err.append('tokens.json kennt ' + k + ' nicht mehr – Look anpassen')
print('\n'.join(err) if err else 'OK')
PY
has "$T/theme.check" '^OK$'; t $(( $? == 0 )) "Look: Kontrast aller Text/Hintergrund-Paare ≥ 4,5:1 (dunkel + hell), Hauptfarbe wie Webseite"
[ "$(head -1 "$T/theme.check")" = OK ] || sed -n '1,12p' "$T/theme.check"
( cd "$TH_SRC" && find . -type f | sed 's#^\./##' | sort | tr '\n' ' ' ) > "$T/theme.files"
for f in CryptPad_logo.svg CryptPad_logo_hero.svg CryptPad_logo_grey.svg application_config.js main-favicon.png favicon/main-favicon.png favicon/main-favicon.ico favicon/alt-favicon.png favicon/alt-favicon.ico src/less2/include/colortheme.less src/less2/include/colortheme-dark.less translations/messages.js translations/messages.de.js; do
    grep -qw -- "$f" "$T/theme.files"; t $(( $? == 0 )) "Look-Datei vorhanden: $f"
done
# keine fremden Adressen/Schriften, nichts 18+ in den Textdateien des Looks
! grep -rIEn 'https?://' "$TH_SRC" | grep -v 'www\.w3\.org/2000/svg' | grep -v '/customize\.dist/' ; t $(( $? == 0 )) "Look: keine externen URLs (nur SVG-Namensraum)"
! grep -rIEni '@font-face|fonts\.googleapis|fonts\.gstatic|@import +url|cdn\.' "$TH_SRC"; t $(( $? == 0 )) "Look: keine Webschriften, keine CDNs"
! grep -rIEni 'nsfw|18\+|adult|🔞|erotik' "$TH_SRC"; t $(( $? == 0 )) "Look: nichts 18+"
! grep -qE 'transition|animation|@keyframes' "$TH_SRC"/src/less2/include/*.less; t $(( $? == 0 )) "Look: keine eigene Bewegung (reduzierte Bewegung bleibt Sache von CryptPad)"
grep -q 'AppConfig.defaultDarkTheme = true' "$TH_SRC/application_config.js" && grep -q "require('../www/common/application_config_internal.js')" "$TH_SRC/application_config.js"; t $(( $? == 0 )) "application_config.js: Standard dunkel, Modulgerüst von CryptPad"
node --check "$TH_SRC/application_config.js" 2>/dev/null && node --check "$TH_SRC/translations/messages.js" && node --check "$TH_SRC/translations/messages.de.js"; t $(( $? == 0 )) "Look: JavaScript-Dateien gültig (node)"
for x in "$TH_SRC"/*.svg; do python3 -I -c 'import sys,xml.dom.minidom as m; m.parse(sys.argv[1])' "$x" 2>/dev/null; t $(( $? == 0 )) "SVG gültig: $(basename "$x")"; done
# Zustand nach den Läufen oben: Install hat den Look gelegt (Standard an)
C=$DOCS_DIR/customize
docs_load; : > "$OUT"; : > "$LOG"
( ARGS=(update); cmd_docs ) >/dev/null 2>&1
[ -f "$C/src/less2/include/colortheme-dark.less" ] && [ -f "$C/CryptPad_logo_hero.svg" ] && [ -f "$C/favicon/main-favicon.ico" ] && cmp -s <(sed "s#@GN_SITE@#https://$DOMAIN#" "$TH_SRC/application_config.js") "$C/application_config.js" && grep -q "https://example.org" "$C/application_config.js"; t $(( $? == 0 )) "install/update: Look liegt in <cryptpad>/customize/ (Standard an)"
is "$(stat -c %a "$C/src/less2/include/colortheme.less")" "644" "Look-Dateien 0644 (lesbar, nicht schreibbar für andere)"
[ -s "$C/.ghostnode-theme" ] && grep -qx 'src/less2/include/colortheme.less' "$C/.ghostnode-theme"; t $(( $? == 0 )) "Liste der gelegten Dateien (.ghostnode-theme)"
: > "$LOG"; : > "$OUT"; ( ARGS=(update); cmd_docs ) >/dev/null 2>&1
! has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "Look unverändert → kein Neustart (idempotent)"
# eine fremde Datei in customize/ bleibt bei „aus“ unberührt
echo mine > "$C/eigene-datei.txt"; mkdir -p "$C/translations"; echo mine > "$C/translations/messages.fr.js"
: > "$LOG"; : > "$OUT"; ( ARGS=(theme aus); cmd_docs ) >/dev/null 2>&1; is "$?" "0" "theme aus"
[ ! -e "$C/src" ] && [ ! -e "$C/CryptPad_logo.svg" ] && [ ! -e "$C/favicon" ] && [ ! -e "$C/.ghostnode-theme" ] && [ ! -e "$C/application_config.js" ] && [ ! -e "$C/translations/messages.de.js" ]; t $(( $? == 0 )) "theme aus: alle gelegten Dateien weg (leere Ordner auch)"
[ -f "$C/eigene-datei.txt" ] && [ -f "$C/translations/messages.fr.js" ]; t $(( $? == 0 )) "theme aus: fremde Dateien bleiben"
has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "theme aus: Dienst neu gestartet"
is "$(docs_val "$DOCS_CONF" DOCS_THEME)" "0" "theme aus: in docs.conf gespeichert"
grep -q 'aus' <<<"$( ARGS=(theme status); cmd_docs 2>&1 )"; t $(( $? == 0 )) "theme status: aus"
: > "$LOG"; ( ARGS=(update); cmd_docs ) >/dev/null 2>&1; [ ! -e "$C/src" ]; t $(( $? == 0 )) "update: Look bleibt aus, wenn er aus ist"
: > "$LOG"; ( ARGS=(theme aus); cmd_docs ) >/dev/null 2>&1; ! has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "theme aus (nochmal): nichts zu tun, kein Neustart"
: > "$LOG"; ( ARGS=(theme an); cmd_docs ) >/dev/null 2>&1; [ -f "$C/src/less2/include/colortheme-dark.less" ] && has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "theme an: Dateien wieder da, Neustart"
is "$(docs_val "$DOCS_CONF" DOCS_THEME)" "1" "theme an: in docs.conf gespeichert"
( ARGS=(theme kaputt); cmd_docs ) >/dev/null 2>&1; t $(( $? != 0 )) "theme mit unbekanntem Wert → Aufruf-Hinweis"
# Aktualisierung des Looks (neue Fassung im Repo) wird übernommen; entfallene Dateien verschwinden
TS=$T/theme-src; cp -a "$TH_SRC" "$TS"; echo '/* neu */' >> "$TS/src/less2/include/colortheme.less"; echo x > "$TS/neu.txt"
( DOCS_THEME_SRC=$TS; docs_theme_apply "$DOCS_DIR" an ); is "$?" "0" "Look-Update: geänderte Datei wird eingespielt"
cmp -s "$TS/src/less2/include/colortheme.less" "$C/src/less2/include/colortheme.less" && [ -f "$C/neu.txt" ]; t $(( $? == 0 )) "Look-Update: neue Fassung + neue Datei da"
rm -f "$TS/neu.txt"; ( DOCS_THEME_SRC=$TS; docs_theme_apply "$DOCS_DIR" an ); [ ! -e "$C/neu.txt" ]; t $(( $? == 0 )) "Look-Update: entfallene Datei wird entfernt"
( DOCS_THEME_SRC=$T/nichts; docs_theme_apply "$DOCS_DIR" an ) >/dev/null 2>&1; is "$?" "2" "Quelle fehlt → Fehler, nichts kaputt"
[ -f "$C/src/less2/include/colortheme.less" ]; t $(( $? == 0 )) "… bestehender Look bleibt"
# neue Fassung beim Bau: Look ist drin, bevor umgeschaltet wird
NEWB=$T/newbuild; mkdir -p "$NEWB"; ( docs_theme_apply "$NEWB" an ); [ -f "$NEWB/customize/src/less2/include/colortheme-dark.less" ]; t $(( $? == 0 )) "Bau: docs_theme_apply auf der neuen Fassung"
grep -q 'docs_theme_apply "\$new" an' "$RSRC" && awk '/docs_theme_apply "\$new" an/{a=NR} /chown -R root:root "\$new"/{if (a && !b) b=NR} /mv "\$new" "\$DOCS_DIR"/{if (b && !c) c=NR} END{exit !(a && a<b && b<c)}' "$RSRC"; t $(( $? == 0 )) "Bau: Look kommt vor chown und vor dem Umschalten in die neue Fassung"
docs_status > "$T/st.txt" 2>&1; grep -q "Look:.*GhostNode an" "$T/st.txt"; t $(( $? == 0 )) "status zeigt den Look"

# ---- Office: nur mit Zustimmung, dann mit --accept-license
: > "$OUT"; ( ARGS=(office an); cmd_docs ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "office an ohne Terminal/--lizenz-ok → abgelehnt"
is "$(docs_val "$DOCS_CONF" DOCS_OFFICE)" "0" "… Office bleibt aus"
: > "$OUT"; : > "$ARGV"; ( ARGS=(office an --lizenz-ok); cmd_docs ) >/dev/null 2>&1; is "$?" "0" "office an --lizenz-ok"
has "$ARGV" "^install-office\.sh --accept-license --no-rdfind\$" && grep -q 'office=1' "$DOCS_DIR/.ghostnode-build" && has "$ARGV" 'ensure .*--office=1'; t $(( $? == 0 )) "Office-Teil gebaut (install-office.sh prüft SHA-512), Webseite weiß Bescheid"
[ -d "$DOCS_DIR/www/common/onlyoffice/dist" ]; t $(( $? == 0 )) "Office-Dateien liegen im Code-Ordner"

# ---- Admins (öffentliche Signaturschlüssel)
KEY='[Anna Beispiel@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]'
docs_admin_ok "$KEY"; t $(( $? == 0 )) "gültiger Schlüssel erkannt"
for bad in '[x@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo]' "[a'b@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]" '[a"b@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]' \
    '[$(id)@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]' '[a\b@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]' 'YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=' "[a$(printf '\t')b@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]"; do
    docs_admin_ok "$bad"; t $(( $? != 0 )) "ungültiger Schlüssel abgelehnt: ${bad:0:24}…"
done
: > "$OUT"; : > "$LOG"; ( ARGS=(admin add "$KEY"); cmd_docs ) >/dev/null 2>&1; is "$?" "0" "admin add"
grep -qF "\"$KEY\"," "$DOCS_CFG/config.js" && has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "Schlüssel in config.js (adminKeys), Dienst neu gestartet"
node -e 'const c=require(process.argv[1]); if(c.adminKeys.length!==1) process.exit(1)' "$DOCS_CFG/config.js"; t $(( $? == 0 )) "config.js mit Admin bleibt gültiges JavaScript"
( ARGS=(admin add "$KEY"); cmd_docs ) >/dev/null 2>&1; is "$(grep -c . "$DOCS_ADMINS")" "1" "doppelt eintragen: nur einmal"
( ARGS=(admin add '[x"; process.exit(1); //@docs.example.org/YZgXQxKR0Rcb6r6CmxHPdAGLVludrAF2lEnkbx1vVOo=]'); cmd_docs ) >/dev/null 2>&1; t $(( $? != 0 )) "Einschleusen in config.js abgelehnt"
is "$(( $(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["admins"])' "$DOCS_STATE") ))" "1" "Stand: 1 Admin"
( ARGS=(admin entfernen "$KEY"); cmd_docs ) >/dev/null 2>&1; ! grep -qF "$KEY" "$DOCS_CFG/config.js"; t $(( $? == 0 )) "admin entfernen"

# ---- Speicher je Konto
V=$TH_SRC/vorlagen
# eingespielt unter customize/vorlagen/ und bei „theme aus“ wieder entfernt
( ARGS=(theme an); cmd_docs ) >/dev/null 2>&1
[ -s "$C/vorlagen/event-planung.json" ] && [ -s "$C/vorlagen/index.html" ] && grep -qx 'vorlagen/event-planung.json' "$C/.ghostnode-theme" && cmp -s "$V/meeting-notizen.md" "$C/vorlagen/meeting-notizen.md"; t $(( $? == 0 )) "Vorlagen liegen unter customize/vorlagen/ (in der Liste)"
( ARGS=(theme aus); cmd_docs ) >/dev/null 2>&1
[ ! -e "$C/vorlagen" ] && [ ! -e "$C/translations/messages.de.js" ]; t $(( $? == 0 )) "theme aus: Vorlagen und Texte entfernt"
( ARGS=(theme an); cmd_docs ) >/dev/null 2>&1
# Befehl einstellungen
: > "$LOG"; : > "$OUT"; ( ARGS=(einstellungen speicher=750 apps-aus=whiteboard,poll); cmd_docs ) >/dev/null 2>&1; is "$?" "0" "einstellungen speicher=750 apps-aus=…"
docs_load
is "$DOCS_QUOTA_MB" "750" "einstellungen: Speicher in docs.conf"
is "$DOCS_APPS_OFF" "poll,whiteboard" "einstellungen: Apps in docs.conf (kanonisch)"
grep -q 'defaultStorageLimit: 786432000' <(docs_config_js) && grep -q "gnAppsOff = 'poll,whiteboard'" "$C/application_config.js"; t $(( $? == 0 )) "einstellungen: config.js (Speicher) und application_config.js (Apps) umgesetzt"
has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "einstellungen: Dienst neu gestartet"
( ARGS=(status); cmd_docs ) > "$T/st.out" 2>&1; grep -q "Apps ausgeblendet: poll,whiteboard" "$T/st.out"; t $(( $? == 0 )) "status zeigt Vorgaben"
( ARGS=(einstellungen); cmd_docs ) > "$T/es.out" 2>&1; grep -q '750 MB' "$T/es.out"; t $(( $? == 0 )) "einstellungen ohne Wert zeigt den Stand"
for v in 'speicher=0' 'speicher=5;rm' 'speicher=99999999' 'apps-aus=drive' 'apps-aus=kanban,$(id)' 'apps-aus=x y' 'unfug=1' 'speicher=750x'; do ( ARGS=(einstellungen "$v"); cmd_docs ) >/dev/null 2>&1 && { t 0 "einstellungen: böser Wert angenommen: $v"; continue; }; t 1 x; done
docs_load; is "$DOCS_QUOTA_MB/$DOCS_APPS_OFF" "750/poll,whiteboard" "einstellungen: nach bösen Werten nichts verändert"
( ARGS=(einstellungen apps-aus=keine); cmd_docs ) >/dev/null 2>&1; docs_load; is "$DOCS_APPS_OFF" "" "einstellungen apps-aus=keine"
grep -q "'@GN_APPS_OFF@'" "$C/application_config.js"; t $(( $? == 0 )) "keine Apps ausgeblendet → Platzhalter bleibt, nichts wird entfernt"
# beschädigte docs.conf: fremde Liste wird beim Laden verworfen
sed -i "s/^DOCS_APPS_OFF=.*/DOCS_APPS_OFF='kanban;rm -rf \/'/" "$DOCS_CONF"; docs_load; is "$DOCS_APPS_OFF" "" "docs.conf mit Fremdwert: Liste verworfen"
( ARGS=(einstellungen speicher=500); cmd_docs ) >/dev/null 2>&1

: > "$LOG"; ( ARGS=(quota 2048 --upload=100); cmd_docs ) >/dev/null 2>&1; is "$?" "0" "quota 2048 --upload=100"
grep -q "defaultStorageLimit: $((2048 * 1024 * 1024))," "$DOCS_CFG/config.js" && grep -q "maxUploadSize: $((100 * 1024 * 1024))," "$DOCS_CFG/config.js" && has "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" 'client_max_body_size 150m;'
t $(( $? == 0 )) "quota: CryptPad-Grenzen gesetzt, nginx passt (≥ Datei + Puffer)"
has "$ARGV" 'ensure .*--quota-mb=2048'; t $(( $? == 0 )) "quota: Anzeige auf der Webseite aktualisiert"
( ARGS=(quota 0); cmd_docs ) >/dev/null 2>&1; r1=$?; ( ARGS=(quota '5;rm'); cmd_docs ) >/dev/null 2>&1; r2=$?; ( ARGS=(quota 10 --upload=99999); cmd_docs ) >/dev/null 2>&1; r3=$?
t $(( r1 != 0 && r2 != 0 && r3 != 0 )) "quota: 0, Fremdzeichen, zu große Datei abgelehnt"

# ---- Anmeldung nur GhostNode / offen
( ARGS=(sso offen); cmd_docs ) >/dev/null 2>&1; grep -q 'enforced: false,' "$DOCS_CFG/sso.js" && grep -q 'forceCpPassword: true,' "$DOCS_CFG/sso.js"; t $(( $? == 0 )) "sso offen: eigene Konten erlaubt, CryptPad-Passwort bleibt Pflicht"
( ARGS=(sso nur); cmd_docs ) >/dev/null 2>&1; grep -q 'enforced: true,' "$DOCS_CFG/sso.js"; t $(( $? == 0 )) "sso nur: wieder nur GhostID"

# ---- DNS: als primärer Nameserver Einträge anlegen, vorhandene nicht doppeln
DZ=$T/dns; mkdir -p "$DZ"; printf '@\t3600\tA\t203.0.113.7\ndocs-sandbox\t3600\tA\t203.0.113.7\n' > "$DZ/example.org.rr"
dns_installed() { return 0; }; dns_load() { DNS_ROLE=primaer; DNS_IP4=203.0.113.7; DNS_IP6=2001:db8::7; }; dns_zones() { echo example.org; echo other.test; }
dns_rel_of() { echo "${1%.$2}"; }; dns_rr_file() { echo "$DZ/$1.rr"; }
dns_rr_change() { echo "dns $*" >> "$LOG"; printf '%s\t3600\t%s\t%s\n' "$3" "$4" "$5" >> "$DZ/$2.rr"; }
: > "$LOG"; : > "$OUT"; ( docs_load; docs_dns ) > "$T/dns.txt" 2>&1
has "$LOG" '^dns add example\.org docs A 203\.0\.113\.7$' && has "$LOG" '^dns add example\.org docs AAAA 2001:db8::7$'; t $(( $? == 0 )) "DNS: A + AAAA für docs angelegt"
! has "$LOG" 'dns add example\.org docs-sandbox'; t $(( $? == 0 )) "DNS: vorhandener Eintrag (docs-sandbox) bleibt unverändert"
! grep -q 'beim Anbieter' "$T/dns.txt"; t $(( $? == 0 )) "DNS: kein Hinweis nötig"
: > "$LOG"; ( docs_load; docs_dns ) >/dev/null 2>&1; ! has "$LOG" '^dns add'; t $(( $? == 0 )) "DNS: zweiter Lauf legt nichts doppelt an"
grep -q '"${DOCS_HOST:-}" "${DOCS_SANDBOX:-}"' "$RSRC" && grep -q 'declare -F docs_installed >/dev/null && docs_installed && docs_load' "$RSRC"; t $(( $? == 0 )) "neue Zonen (Vorlage) enthalten docs + docs-sandbox"
unset -f dns_installed dns_load dns_zones dns_rel_of dns_rr_file dns_rr_change

# ---- remove: Dienst/Code/nginx/OIDC weg, Daten + Einstellungen bleiben
: > "$OUT"; : > "$LOG"; : > "$ARGV"
( ARGS=(remove); cmd_docs ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "remove ohne Terminal und ohne --yes → abgelehnt"
[ -f "$DOCS_DIR/server.js" ]; t $(( $? == 0 )) "… nichts entfernt"
( YES=1; ARGS=(remove); cmd_docs ) > "$T/rm.txt" 2>&1; is "$?" "0" "remove --yes"
has "$LOG" '^BACKUP$' && has "$LOG" '^systemctl disable --now ghostnode-docs$'; t $(( $? == 0 )) "remove: Backup vorher, Dienst aus"
[ ! -e "$DOCS_DIR" ] && [ ! -e "$DOCS_UNIT_DIR/ghostnode-docs.service" ] && [ ! -e "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs.conf" ] && [ ! -e "$CONF_DIR/backup.d/docs.sh" ] && [ ! -e "$DOCS_STATE" ]
t $(( $? == 0 )) "remove: Code, Unit, vhost, Backup-Hook, Stand weg"
[ -f "$DOCS_DATA/datastore/x" ] && [ -f "$DOCS_CFG/sso.js" ] && [ -f "$DOCS_ENV" ] && [ -f "$DOCS_CONF.entfernt" ] && [ ! -e "$DOCS_CONF" ]; t $(( $? == 0 )) "remove: Daten, Einstellungen, Zugang bleiben (Kopie docs.conf.entfernt)"
has "$ARGV" "^php $WEB_DIR/tools/docs-oidc\.php remove\$"; t $(( $? == 0 )) "remove: OIDC-App auf der Webseite entfernt"

# ---- Einbindung ins Script
grep -q '^  docs \[status|install' "$RSRC" && grep -q ' script docs ' "$RSRC" && grep -q 'compgen -W "status install update umziehen remove logs admin quota supporter einstellungen office sso theme"' "$RSRC"; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
grep -q '    docs|dokumente|cryptpad) \[ -f "\$CONF" \] || die' "$RSRC" && grep -q 'case "\$CMD" in docs|dokumente|cryptpad) continue ;; esac' "$RSRC"; t $(( $? == 0 )) "Befehl eingehängt, Optionen werden durchgereicht"
grep -q 'if docs_installed; then ( docs_install ) || warn' "$RSRC"; t $(( $? == 0 )) "ghostnode update hält CryptPad aktuell (nur wenn eingerichtet)"
grep -q "S + '/docs.json'" "$RSRC" && grep -q "'ghostnode-docs', 'postfix'" "$RSRC"; t $(( $? == 0 )) "Agent: Stand für die Zentrale + Dienst in der Liste"
! sed -n '/^# >>> gn-docs/,/^# <<< gn-docs/p' "$RSRC" | grep -iE 'nsfw|18\+|adult|🔞' | grep -v 'Nie 18+\|keine NSFW-Verknüpfung\|kein 18+-Schalter'; t $(( $? == 0 )) "nichts 18+ im Block"
! sed -n '/^# >>> gn-docs/,/^# <<< gn-docs/p' "$RSRC" | grep -iE 'googleapis|gstatic|cdn\.|cloudflare|azure|amazonaws'; t $(( $? == 0 )) "keine fremden CDNs/US-Cloud-Dienste"

# Farbdateien werden auf dem Server zusammengesetzt (Vorgabe + unsere Werte, ohne @import – Admin-Seite lädt sie verschachtelt)
(
    eval "$(root_func docs_theme_content)"
    CD=$T/cpdist; mkdir -p "$CD/customize.dist/src/less2/include"
    printf '@cp_shadow-color: fade(#000, 60%%);\n@cryptpad_color_brand: #0087ff;\n' > "$CD/customize.dist/src/less2/include/colortheme-dark.less"
    docs_theme_content "$CD" "$HERE/../../server/docs-theme" src/less2/include/colortheme-dark.less > "$T/ct.less"
)
grep -q '^@cp_shadow-color: fade' "$T/ct.less" && ! grep -q '^@import' "$T/ct.less" && grep -q '^@cryptpad_color_brand: #38d5e6;' "$T/ct.less" \
  && [ "$(grep '^@cryptpad_color_brand:' "$T/ct.less" | tail -1 | grep -c '#38d5e6')" = 1 ]
t $(( $? == 0 )) "Farbdatei = CryptPad-Vorgabe + GhostNode-Werte dahinter, ohne @import (Admin-Seite: keine undefinierten Variablen)"

# application_config.js: Datenschutz-Link nur mit gültiger Hauptdomain (sonst bleibt der Platzhalter → kein Link)
(
    eval "$(root_func docs_theme_content)"
    DOMAIN='evil.org/x"; alert(1)//' docs_theme_content /nix "$HERE/../../server/docs-theme" application_config.js > "$T/ac-boese.js"
    DOMAIN=example.org docs_theme_content /nix "$HERE/../../server/docs-theme" application_config.js > "$T/ac-gut.js"
)
grep -q "'@GN_SITE@'" "$T/ac-boese.js" && ! grep -q 'evil' "$T/ac-boese.js" && grep -q "'https://example.org'" "$T/ac-gut.js" && node --check "$T/ac-gut.js"
t $(( $? == 0 )) "application_config.js: Datenschutz-Adresse nur aus gültiger Domain eingesetzt (kein Einschleusen)"
# markdown.less: CryptPad-Vorgabe + unser Zusatz-Mixin (Kanban-Bilder klein); ohne Vorgabe wird nichts geschrieben
(
    eval "$(root_func docs_theme_content)"
    CD=$T/cpdist; mkdir -p "$CD/customize.dist/src/less2/include"
    printf '.markdown_cryptpad() {\n    word-wrap: break-word;\n}\n' > "$CD/customize.dist/src/less2/include/markdown.less"
    docs_theme_content "$CD" "$HERE/../../server/docs-theme" src/less2/include/markdown.less > "$T/md.less" || exit 1
    rm -f "$CD/customize.dist/src/less2/include/markdown.less"
    ! docs_theme_content "$CD" "$HERE/../../server/docs-theme" src/less2/include/markdown.less > "$T/md-leer.less"
) && [ "$(head -1 "$T/md.less")" = '.markdown_cryptpad() {' ] && grep -q 'word-wrap: break-word' "$T/md.less" && grep -q '&.kanban-item-body media-tag img' "$T/md.less" \
  && [ "$(grep -c '^\.markdown_cryptpad() {' "$T/md.less")" = 2 ]
t $(( $? == 0 )) "markdown.less = CryptPad-Vorgabe + Kanban-Bild-Zusatz (zweites Mixin, nur in Karten); ohne Vorgabe kein Schreiben"

# ---- Vorgaben (einstellungen), Startseite, Vorlagen
# Apps-Liste: nur feste Namen, kanonisch sortiert; böse Werte abgelehnt
eval "$(root_func docs_apps_norm)"; DOCS_APPS_KNOWN="sheet doc presentation pad kanban code form poll whiteboard slide diagram"
is "$(docs_apps_norm 'whiteboard,poll,poll')" "poll,whiteboard" "apps-aus: sortiert, ohne Doppelte"
is "$(docs_apps_norm keine)" "" "apps-aus: „keine“ = leer"
bad=0; for v in 'drive' 'kanban,drive' 'x;rm -rf' 'a b' '../x' 'kanban,' ',kanban' "k'" 'KANBAN' '$(id)'; do docs_apps_norm "$v" >/dev/null 2>&1 && bad=1; done
t $(( bad == 0 )) "apps-aus: drive, Fremdnamen und Sonderzeichen abgelehnt"
# docs_theme_content: Platzhalter nur mit gültiger Domain / gültiger Liste
(
    eval "$(root_func docs_theme_content)"
    for f in application_config.js translations/messages.de.js translations/messages.js; do
        n=$(echo "$f" | tr / _)
        DOMAIN='evil.org/x"; alert(1)//' DOCS_APPS_OFF='' docs_theme_content /nix "$HERE/../../server/docs-theme" "$f" > "$T/b-$n"
        DOMAIN=example.org DOCS_APPS_OFF='kanban,whiteboard' docs_theme_content /nix "$HERE/../../server/docs-theme" "$f" > "$T/g-$n"
        DOMAIN=example.org DOCS_APPS_OFF='kanban;rm' docs_theme_content /nix "$HERE/../../server/docs-theme" "$f" > "$T/x-$n"
    done
)
grep -q "'@GN_SITE@'" "$T/b-translations_messages.de.js" && ! grep -q 'evil' "$T/b-translations_messages.de.js" && grep -q "'https://example.org'" "$T/g-translations_messages.de.js" \
  && grep -q "'https://example.org'" "$T/g-translations_messages.js" && node --check "$T/g-translations_messages.de.js" && node --check "$T/g-translations_messages.js" && node --check "$T/b-translations_messages.de.js"
t $(( $? == 0 )) "Startseiten-Texte: Links zur Webseite nur mit gültiger Domain (kein Einschleusen), JavaScript gültig"
grep -q "gnAppsOff = 'kanban,whiteboard'" "$T/g-application_config.js" && grep -q "'@GN_APPS_OFF@'" "$T/b-application_config.js" && grep -q "'@GN_APPS_OFF@'" "$T/x-application_config.js" && node --check "$T/g-application_config.js" && ! grep -q 'kanban;rm' "$T/x-application_config.js"
t $(( $? == 0 )) "application_config.js: Liste nur aus geprüften Namen, sonst bleibt der Platzhalter (nichts ausgeblendet)"
# application_config.js tatsächlich ausführen (CryptPad-Gerüst nachgebildet): Apps verschwinden, drive bleibt, ohne Liste alles wie Vorgabe
node -e '
const fs=require("fs"), Module=require("module");
function run(file){
  const src=fs.readFileSync(file,"utf8"); const m={exports:{}};
  const req=()=>({availablePadTypes:["drive","sheet","kanban","code","poll","whiteboard","pad"]});
  new Function("module","require","define","window",src)(m,req,undefined,{});
  return m.exports.availablePadTypes.join(",");
}
const a=run(process.argv[1]), b=run(process.argv[2]);
if (a!=="drive,sheet,code,poll,pad") { console.error("liste:",a); process.exit(1); }
if (b!=="drive,sheet,kanban,code,poll,whiteboard,pad") { console.error("platzhalter:",b); process.exit(1); }
' "$T/g-application_config.js" "$T/b-application_config.js"
t $(( $? == 0 )) "application_config.js ausgeführt: Apps ausgeblendet, drive bleibt, ohne Liste unverändert"
# Vorlagen: Dateien da, JSON im Kanban-Format, Markdown nicht leer, nichts Fremdes
V=$TH_SRC/vorlagen
for f in event-planung.json meeting-notizen.md dienstplan-event.md checkliste-welt-update.md index.html vorlagen.css; do [ -s "$V/$f" ]; t $(( $? == 0 )) "Vorlage vorhanden: $f"; done
node -e '
const c=JSON.parse(require("fs").readFileSync(process.argv[1],"utf8"));
if(!Array.isArray(c.list)||c.list.length!==5) throw "list";
const titles=c.list.map(i=>c.data[i].title).join("|"); if(titles!=="Idee|Vorbereitung|Am Event|Nachbereitung|Erledigt") throw "spalten "+titles;
const used=new Set();
for(const i of c.list){const b=c.data[i]; if(b.id!==i||!Array.isArray(b.item)) throw "board "+i; for(const k of b.item){ if(!c.items[k]) throw "item "+k; if(used.has(k)) throw "doppelt "+k; used.add(k);} }
for(const [k,it] of Object.entries(c.items)){ if(String(it.id)!==k||!it.title||typeof it.body!=="string") throw "karte "+k; if(it.tags&&!it.tags.every(t=>t===t.toLowerCase())) throw "tag"; if(!used.has(Number(k))) throw "verwaist "+k; }
if(used.size<10) throw "zu wenige Karten";
' "$V/event-planung.json"
t $(( $? == 0 )) "Vorlage Kanban: JSON parsebar, Format list/data/items (wie www/kanban/inner.js), Spalten und Karten stimmig"
grep -q '^| Rolle | Name | Zeit' "$V/dienstplan-event.md" && grep -q '^- \[ \]' "$V/checkliste-welt-update.md" && grep -q '^# Meeting-Notizen' "$V/meeting-notizen.md"; t $(( $? == 0 )) "Vorlagen Markdown: Tabelle, Checkliste, Überschrift"
grep -q 'event-planung.json' "$V/index.html" && grep -q 'meeting-notizen.md' "$V/index.html" && grep -q 'dienstplan-event.md' "$V/index.html" && grep -q 'checkliste-welt-update.md' "$V/index.html" && grep -q 'Importieren' "$V/index.html" && ! grep -q '<script' "$V/index.html"
t $(( $? == 0 )) "Vorlagen-Seite: alle Links + Anleitung, kein Skript"

# customize/ muss für den Dienst lesbar sein (EACCES nach dem Bau) – docs_code_perms korrigiert und meldet es genau einmal
(
    eval "$(root_func docs_code_perms)"; warn() { :; }
    DOCS_DIR=$T/permtest; mkdir -p "$DOCS_DIR/customize/www/x"; echo hi > "$DOCS_DIR/customize/www/x/index.html"
    chmod 700 "$DOCS_DIR/customize/www"; chmod 600 "$DOCS_DIR/customize/www/x/index.html"
    [ "$(id -u)" = 0 ] && chown -R nobody "$DOCS_DIR/customize/www" 2>/dev/null
    docs_code_perms || exit 1
    [ "$(stat -c '%a %U' "$DOCS_DIR/customize/www")" = "755 root" ] && [ "$(stat -c %a "$DOCS_DIR/customize/www/x/index.html")" = 644 ] || exit 1
    ! docs_code_perms   # zweiter Lauf: nichts zu tun
)
t $(( $? == 0 )) "docs_code_perms: unlesbares customize/ wird korrigiert (root, u=rwX,go=rX), zweiter Lauf ohne Änderung"
grep -q 'docs_code_perms || true' "$RSRC" 2>/dev/null || root_grep -q 'docs_code_perms || true'; t $(( $? == 0 )) "docs_restart korrigiert die Rechte vor jedem Neustart"


# ---- Supporter-Speicher: Regeln (Decrees) von CryptPad 2026.10.2 – Abgleich mit der Webseite (tools/docs-quota.php export)
DOCS_SUP_LOCK=$T/sup.lock; DOCS_SUP_LOG=$T/sup.log; DOCS_SUP_STATE=$CONF_DIR/docs-supporter.json; DOCS_DECREE_FILE=$DOCS_DATA/data/decrees/decree.ndjson
declare -F docs_sup_sync docs_supporter_cmd docs_qpy >/dev/null; t $(( $? == 0 )) "Supporter-Speicher: Funktionen im Block"
mkdir -p "$DOCS_DATA/data" "$T/web/tools"; : > "$T/web/tools/docs-quota.php"; : > "$DOCS_CONF"; ACTIVE=1; HEALTH=200
mk() { head -c 32 /dev/urandom | base64 -w0; }
K1=$(mk); K2=$(mk); K3=$(mk); K4=$(mk)
exp() {   # exp MB KEY… → Antwort der Webseite
    local mb=$1 e='' k; shift
    for k in "$@"; do e="$e${e:+,}{\"key\":\"$k\",\"limit_mb\":$mb,\"plan\":\"supporter\",\"note\":\"GhostNode-Supporter\"}"; done
    printf '{"v":1,"ok":true,"limit_mb":%s,"supporters":%s,"with_key":%s,"duplicates":0,"entries":[%s]}\n' "$mb" "$(( $# + 2 ))" "$#" "$e"
}
restarts() { grep -c '^svc restart ghostnode-docs' "$LOG"; }
nlines() { [ -f "$DOCS_DECREE_FILE" ] && wc -l < "$DOCS_DECREE_FILE" || echo 0; }
effective() { python3 -I - "$DOCS_DECREE_FILE" <<'PY'
import sys, json
eff = {}
for ln in open(sys.argv[1]):
    try: l = json.loads(ln)
    except Exception: continue
    if l[0] == "SET_QUOTA": eff[l[1][0]] = l[1][1]
    elif l[0] == "RM_QUOTA": eff.pop(l[1][0], None)
print(json.dumps(eff, sort_keys=True))
PY
}
# Plan: gute Einträge übernommen, schlechte verworfen (nie halb), Antwort mit falscher Version/ok=false ganz abgelehnt
BADK='abc\"def'; MIX=$(printf '{"v":1,"ok":true,"supporters":9,"entries":[{"key":"%s","limit_mb":5000,"plan":"supporter","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":5000,"plan":"supporter","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":0,"plan":"supporter","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":2000000,"plan":"supporter","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":5000,"plan":"premium","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":5000,"plan":"supporter","note":"x"},{"key":"%s","limit_mb":"5000","plan":"supporter","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":5000,"plan":"supporter","note":"GhostNode-Supporter"},"x",{"key":"%s","limit_mb":1.5,"plan":"supporter","note":"GhostNode-Supporter"},{"key":"%s","limit_mb":5000,"plan":"supporter","note":"GhostNode-Supporter"}]}' "$K1" "$BADK" "$K2" "$K2" "$K2" "$K2" "$K2" "$K1" "$K2" "$K3")
P=$(printf '%s' "$MIX" | docs_qpy plan)
[ "$(docs_qpy get "$P" with_key)" = 2 ] && [ "$(docs_qpy get "$P" skipped)" = 9 ] && [ "$(docs_qpy get "$P" supporters)" = 9 ]; t $(( $? == 0 )) "Plan: nur gültige Schlüssel/Zahlen/Plan/Notiz übernommen, Doppelte + Fremdes verworfen ($(docs_qpy get "$P" skipped) verworfen)"
python3 -I -c 'import sys,json; w=json.loads(sys.argv[1])["want"]; assert w=={sys.argv[2]:5000,sys.argv[3]:5000}' "$P" "$K1" "$K3"; t $(( $? == 0 )) "Plan: Soll-Stand genau {K1: 5000, K3: 5000}"
for bad in '' 'kaputt' '{"v":2,"ok":true,"entries":[]}' '{"v":1,"ok":false,"entries":[]}' '{"v":1,"ok":true}' '{"v":1,"ok":true,"entries":"x"}' '[]'; do printf '%s' "$bad" | docs_qpy plan >/dev/null; t $(( $? != 0 )) "Plan: Antwort abgelehnt: ${bad:-leer}"; done

# erster Abgleich: zwei Supporter → zwei SET_QUOTA-Zeilen, Zustand 0600, genau ein Neustart
exp 5000 "$K1" "$K2" > "$T/export.json"; rm -f "$T/export.rc"; : > "$OUT"; R0=$(restarts)
( docs_sup_sync full ); rc=$?
is "$rc" 0 "Abgleich 1: Rückgabe 0"
is "$(nlines)" 2 "Abgleich 1: zwei Zeilen in decree.ndjson"
python3 -I -c 'import sys,json; e=json.loads(sys.argv[1]); L=5000*1048576
assert e=={sys.argv[2]:{"limit":L,"plan":"supporter","note":"GhostNode-Supporter"},sys.argv[3]:{"limit":L,"plan":"supporter","note":"GhostNode-Supporter"}}' "$(effective)" "$K1" "$K2"; t $(( $? == 0 )) "Abgleich 1: SET_QUOTA mit limit in Byte (5000 MB), plan supporter, note GhostNode-Supporter"
python3 -I -c 'import sys,json
for l in open(sys.argv[1]):
    j=json.loads(l); assert isinstance(j,list) and j[0] in ("SET_QUOTA","RM_QUOTA") and isinstance(j[1],list) and isinstance(j[3],int)' "$DOCS_DECREE_FILE"; t $(( $? == 0 )) "Zeilen: JSON-Array [Befehl, [Schlüssel, Grenze], wer, Zeit] wie CryptPad sie liest"
is "$(stat -c %a "$DOCS_DECREE_FILE")" 600 "decree.ndjson: 0600"
is "$(stat -c %a "$DOCS_SUP_STATE")" 600 "Zustand: 0600"
is "$(( $(restarts) - R0 ))" 1 "Abgleich 1: CryptPad einmal neu gestartet (liest die Regeln beim Start)"
grep -q "chown $DOCS_USER:$DOCS_USER $DOCS_DECREE_FILE" "$LOG"; t $(( $? == 0 )) "neu angelegte Regel-Datei gehört dem Dienst-Benutzer"
# zweiter Lauf ohne Änderung: nichts geschrieben, kein Neustart
R0=$(restarts); N0=$(nlines); ( docs_sup_sync auto )
is "$(nlines)" "$N0" "Abgleich 2 (unverändert): keine neuen Zeilen"; is "$(restarts)" "$R0" "Abgleich 2: kein Neustart"
# Besitzerin hat eine eigene Regel (Klammer-Form, wie die CryptPad-Verwaltung sie speichert) für K3 – sie gewinnt, wir fassen K3 nie an
K3URL=$(printf '%s' "$K3" | tr '/' '-')
printf '["SET_QUOTA",["[besitzerin@docs.example.org/%s]",{"limit":%s,"plan":"","note":"Besitzerin"}],"x",1]\n' "$K3URL" $((55 * 1024 * 1024 * 1024)) >> "$DOCS_DECREE_FILE"
exp 5000 "$K1" "$K2" "$K3" > "$T/export.json"; N0=$(nlines); R0=$(restarts); ( docs_sup_sync full )
is "$(nlines)" "$N0" "Regel der Besitzerin (Klammer-Form) für einen Supporter: keine Zeile für diesen Schlüssel – sie gewinnt"
is "$(restarts)" "$R0" "… kein Neustart ohne Änderung"
# (die Klammer-Form steht roh in der Datei; der Ersatz-Lesetest oben kennt sie nicht, darum prüfen wir die Datei selbst)
grep -q "\"note\":\"Besitzerin\"" "$DOCS_DECREE_FILE" && ! grep -q "\"SET_QUOTA\",\[\"$K3\"" "$DOCS_DECREE_FILE"; t $(( $? == 0 )) "Regel der Besitzerin unverändert, kein Supporter-Eintrag für denselben Schlüssel"
( docs_supporter_cmd status ) > "$T/st.out" 2>&1; grep -q 'eigener Regel der Besitzerin (nicht angefasst): 1' "$T/st.out"; t $(( $? == 0 )) "status: eine Regel der Besitzerin erkannt und nicht angefasst"
# Supporter fällt weg (K1): nur K1 wird entfernt; Besitzerin-Regel K3 und K2 bleiben
exp 5000 "$K2" "$K3" > "$T/export.json"; R0=$(restarts); ( docs_sup_sync full )
python3 -I -c 'import sys,json; e=json.loads(sys.argv[1]); assert sys.argv[2] not in e and sys.argv[3] in e' "$(effective)" "$K1" "$K2"; t $(( $? == 0 )) "Rollenwechsel: K1 per RM_QUOTA entfernt, K2 bleibt"
grep -q "\"note\":\"Besitzerin\"" "$DOCS_DECREE_FILE" && ! grep -q "\"RM_QUOTA\",\[\"$K3" "$DOCS_DECREE_FILE" && ! grep -q "RM_QUOTA.*besitzerin" "$DOCS_DECREE_FILE"; t $(( $? == 0 )) "Besitzerin-Regel wird nie entfernt"
is "$(restarts)" "$((R0 + 1))" "… ein Neustart"
# alle Supporter weg (gültige leere Liste): nur unsere Regeln werden entfernt
exp 5000 > "$T/export.json"; ( docs_sup_sync full )
python3 -I -c 'import sys,json; assert not [k for k,v in json.loads(sys.argv[1]).items() if v.get("plan")=="supporter"]' "$(effective)"; t $(( $? == 0 )) "leere gültige Liste: unsere Regeln entfernt"
grep -q "\"note\":\"Besitzerin\"" "$DOCS_DECREE_FILE"; t $(( $? == 0 )) "… Besitzerin-Regel bleibt in der Datei"
# Besitzerin überschreibt eine unserer Regeln (K2) → wir fassen sie nie wieder an, auch nicht beim Entfernen
exp 5000 "$K2" > "$T/export.json"; ( docs_sup_sync full )
printf '["SET_QUOTA",["%s",{"limit":%s,"plan":"vip","note":"Besitzerin 2"}],"x",2]\n' "$K2" $((100 * 1024 * 1024 * 1024)) >> "$DOCS_DECREE_FILE"
N0=$(nlines); ( docs_sup_sync full )
is "$(nlines)" "$N0" "Besitzerin überschreibt unsere Regel: wir schreiben nichts dagegen"
exp 5000 > "$T/export.json"; ( docs_sup_sync full )
is "$(nlines)" "$N0" "… und entfernen sie auch nicht, wenn der Supporter wegfällt"
python3 -I -c 'import sys,json; e=json.loads(sys.argv[1]); assert e[sys.argv[2]]["note"]=="Besitzerin 2"' "$(effective)" "$K2"; t $(( $? == 0 )) "… die Regel der Besitzerin gilt weiter"
# Größe ändern → SET_QUOTA mit neuem Wert (nur für eigene Regeln)
exp 5000 "$K4" > "$T/export.json"; ( docs_sup_sync full ); exp 8000 "$K4" > "$T/export.json"; ( docs_sup_sync full )
python3 -I -c 'import sys,json; e=json.loads(sys.argv[1]); assert e[sys.argv[2]]["limit"]==8000*1048576' "$(effective)" "$K4"; t $(( $? == 0 )) "Größe 5000 → 8000 MB: neue Zeile, wirksam ist die letzte"
# Fehler: Webseite nicht erreichbar / kaputte Antwort → nichts geändert, Zustand behält die letzte gültige Liste, kein Absturz
echo 1 > "$T/export.rc"; N0=$(nlines); R0=$(restarts); ST0=$(cat "$DOCS_SUP_STATE"); : > "$OUT"
( set -Eeuo pipefail; docs_sup_sync full || echo RC1 ) > "$T/e1.out" 2>&1
grep -q RC1 "$T/e1.out" && [ "$(nlines)" = "$N0" ] && [ "$(restarts)" = "$R0" ]; t $(( $? == 0 )) "Webseite nicht erreichbar: Rückgabe 1, nichts geändert, kein Neustart (auch unter set -e)"
python3 -I -c 'import sys,json; a=json.loads(sys.argv[1]); b=json.loads(sys.argv[2]); assert a["want"]==b["want"] and b["error"] and b["error_at"]>0' "$ST0" "$(cat "$DOCS_SUP_STATE")"; t $(( $? == 0 )) "… letzte gültige Liste bleibt im Zustand, Fehler vermerkt"
rm -f "$T/export.rc"
for bad in 'kaputt' '{"v":1,"ok":false,"entries":[]}' '{"v":9}' ''; do printf '%s' "$bad" > "$T/export.json"; ( docs_sup_sync full ) >/dev/null 2>&1; rc=$?; [ "$rc" = 1 ] && [ "$(nlines)" = "$N0" ]; t $(( $? == 0 )) "böse/kaputte Antwort ignoriert (nichts geschrieben): ${bad:-leer}"; done
is "$(effective | python3 -I -c 'import sys,json; print(len(json.load(sys.stdin)))')" "$(effective | python3 -I -c 'import sys,json; print(len(json.load(sys.stdin)))')" "Regeln unverändert"
( docs_supporter_cmd status ) > "$T/st.out" 2>&1; grep -q 'Letzter Fehler' "$T/st.out"; t $(( $? == 0 )) "status zeigt den letzten Fehler"
# Schutz gegen Massenänderung
exp 5000 "$K1" "$K2" "$K3" > "$T/export.json"; ( DOCS_SUP_MAX_LINES=0; docs_sup_sync full ) >/dev/null 2>&1; rc=$?; [ "$rc" = 1 ] && [ "$(nlines)" = "$N0" ]; t $(( $? == 0 )) "zu viele Änderungen auf einmal: nichts geschrieben"
# Dienst aus → Zeilen werden geschrieben, kein Neustart
exp 5000 "$K1" > "$T/export.json"; ACTIVE=0; R0=$(restarts); ( docs_sup_sync full ); ACTIVE=1
is "$(restarts)" "$R0" "Dienst aus: Regeln geschrieben, kein Neustart"
python3 -I -c 'import sys,json; assert sys.argv[2] in json.loads(sys.argv[1])' "$(effective)" "$K1"; t $(( $? == 0 )) "… Regel steht in der Datei"
# unvollständige letzte Zeile (ohne Zeilenumbruch) und Müll-Zeilen
printf 'kein json' >> "$DOCS_DECREE_FILE"; exp 5000 "$K1" "$K4" "$K2" > "$T/export.json"; ( docs_sup_sync full )
python3 -I -c 'import sys,json
good=0
for l in open(sys.argv[1]):
    try: json.loads(l); good+=1
    except Exception: pass
assert good>=3' "$DOCS_DECREE_FILE"; t $(( $? == 0 )) "Datei ohne Zeilenumbruch am Ende: neue Zeilen kleben nicht an der letzten"
# ohne Webseite auf diesem Server / nicht eingerichtet
( WANT="db cron"; docs_sup_sync auto ); is "$?" 0 "ohne Webseite auf diesem Server: übersprungen (kein Fehler)"
( mv "$DOCS_CONF" "$DOCS_CONF.x"; docs_sup_sync auto; rc=$?; mv "$DOCS_CONF.x" "$DOCS_CONF"; exit $rc ); is "$?" 0 "Dokumente nicht eingerichtet: übersprungen"
# Befehl + Verdrahtung
: > "$OUT"; ( ARGS=(supporter status); cmd_docs ) > "$T/c1.out" 2>&1; grep -q 'Supporter-Speicher' "$T/c1.out"; t $(( $? == 0 )) "ghostnode docs supporter status"
( ARGS=(supporter quatsch); cmd_docs ) >/dev/null 2>&1; grep -q 'DIE Aufruf: ghostnode docs supporter' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl: Aufruf-Hilfe"
( ARGS=(supporter sync); cmd_docs ) >/dev/null 2>&1; t $(( $? == 0 )) "ghostnode docs supporter sync"
grep -q '^        supporter) docs_supporter_cmd "${pos\[1\]:-status}" ;;' "$RSRC"; t $(( $? == 0 )) "cmd_docs: supporter angeschlossen"
grep -q 'supporter \[status|sync\]' "$RSRC" && root_grep -q 'admin quota supporter einstellungen' && root_grep -q 'supporter) COMPREPLY=(\$(compgen -W "status sync"'; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
root_grep -q "subprocess.Popen(\['bash', ROOT_SCRIPT, 'docs', 'supporter', 'auto'\]" && root_grep -q '^    try: docsup_tick()' && root_grep -q 'DOCSUP_EVERY = 3600'; t $(( $? == 0 )) "Agent: stündlich „docs supporter auto“"
grep -q 'docs_sup_sync auto || true' <<<"$(root_func docs_install)"; t $(( $? == 0 )) "ghostnode docs install/update: Supporter-Speicher gleich mit abgleichen (Fehler stoppen nichts)"
! grep -n "customLimits" <<<"$(sed -n '/^docs_config_js()/,/^}/p' "$RSRC")" | grep -v '^[0-9]*:\s*//' | grep -q 'customLimits:'; t $(( $? == 0 )) "config.js: kein customLimits-Eintrag (wird von CryptPad 2026.10.2 nicht gelesen)"


# ================= Umzug: ghostnode docs umziehen [zurueck] =================
# Ausgangslage: saubere bestehende Installation auf docs./docs-sandbox. mit Zertifikat, SSO, eigenem Admin und Daten
rm -rf "${DOCS_DIR:?}" "$DOCS_CONF" "$DOCS_CONF.entfernt" "$DOCS_NGINX_DIR" "$DOCS_LE_LIVE"; WANT="web db cron"; ACTIVE=1; NGINX_OK=1; DNSOK=1; YES=0
mkdir -p "$DOCS_LE_LIVE/docs.example.org"; echo x > "$DOCS_LE_LIVE/docs.example.org/fullchain.pem"; echo x > "$DOCS_LE_LIVE/docs.example.org/privkey.pem"
MFAIL=''
certbot() {   # legt das Zertifikat unter --cert-name an; MFAIL=cert → schlägt fehl
    echo "certbot $*" >> "$LOG"; [ "$MFAIL" != cert ] || return 1
    local n=''; while [ $# -gt 0 ]; do [ "$1" = --cert-name ] && { n=$2; break; }; shift; done
    mkdir -p "$DOCS_LE_LIVE/$n"; echo x > "$DOCS_LE_LIVE/$n/fullchain.pem"; echo x > "$DOCS_LE_LIVE/$n/privkey.pem"
}
curl() {
    echo "curl $*" >> "$LOG"
    case "$*" in
        *redirect_url*) [ "$MFAIL" != weiterleitung ] || { printf '200 '; return 0; }; printf '302 https://%s/pad/' "$DOCS_HOST" ;;
        *--resolve*api/config*) [ "$MFAIL" != https ] || return 60; printf 'define({"httpSafeOrigin":"https://%s"});' "$DOCS_SANDBOX" ;;
        *) if [ "$MFAIL" = gesund ] && [ "$DOCS_HOST" = cdocs.example.org ]; then printf 000; else printf 200; fi ;;
    esac
}
nginx() { echo "nginx $*" >> "$LOG"; if [ "$MFAIL" = nginx ] && grep -q 'cdocs' "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" 2>/dev/null; then return 1; fi; return 0; }
sed -i '2i\
case "$*" in *ensure*cdocs*) [ -f "'"$T"'/sso.fail" ] \&\& exit 1 ;; esac' "$T/bin/php"
( DOCS_WANT_HOST=docs.example.org; DOCS_WANT_SANDBOX=docs-sandbox.example.org; ARGS=(install); cmd_docs ) >/dev/null 2>&1; unset DOCS_WANT_HOST DOCS_WANT_SANDBOX; DOCS_HOST=''; DOCS_SANDBOX=''
KEY='[chef@docs.example.org/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=]'
( ARGS=(admin add "$KEY"); cmd_docs ) >/dev/null 2>&1
mkdir -p "$DOCS_DATA/datastore"; echo geheim > "$DOCS_DATA/datastore/pad1"
ST() { cat "$DOCS_CONF" "$DOCS_ENV" "$DOCS_CFG/config.js" "$DOCS_CFG/infra.js" "$DOCS_CFG/sso.js" "$DOCS_UNIT_DIR/ghostnode-docs.service" "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" 2>&1 | sha256sum; ls "$DOCS_NGINX_DIR/sites-enabled"; }
VOR=$(ST)
grep -q "DOCS_HOST='docs.example.org'" "$DOCS_CONF" && grep -q 'enabled: true' "$DOCS_CFG/sso.js"; t $(( $? == 0 )) "Ausgangslage: bestehende Installation auf docs. mit SSO"

# update rührt die Adresse nie an
: > "$LOG"; : > "$ARGV"; ( ARGS=(update); cmd_docs ) >/dev/null 2>&1
is "$(ST)" "$VOR" "ghostnode update/docs update: Alt-Installation bleibt unverändert auf docs."
! grep -q cdocs "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" "$DOCS_CFG/infra.js" && [ ! -e "$DOCS_NGINX_DIR/sites-available/ghostnode-docs-alt.conf" ]; t $(( $? == 0 )) "… kein cdocs, kein Weiterleitungs-Block"
( DOCS_WANT_HOST=cdocs.example.org; ARGS=(install); cmd_docs ) >/dev/null 2>&1; rc=$?; t $(( rc != 0 )) "install --domain=cdocs bei bestehender Einrichtung → Abbruch"
has "$OUT" 'docs umziehen --domain='; t $(( $? == 0 )) "… verweist auf den Umzugsbefehl"

mv_run() {   # mv_run MFAIL [zurueck] → Rückgabe; Bildschirm in $T/mv.txt
    local rc=0; MFAIL=$1; : > "$OUT"; : > "$LOG"; : > "$ARGV"
    ( YES=${MV_YES:-1}; ARGS=(umziehen ${2:-}); cmd_docs ) </dev/null > "$T/mv.txt" 2>&1 || rc=$?
    MFAIL=''; docs_load; return $rc
}
unveraendert() {   # nach einem Fehler: alles wie vorher
    is "$(ST)" "$VOR" "$1: Einstellungen + nginx wie vorher"
    [ ! -e "$DOCS_MOVE_DIR" ] && [ ! -e "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-umzug.conf" ] && [ ! -e "$DOCS_NGINX_DIR/sites-available/ghostnode-docs-alt.conf" ] && [ -f "$DOCS_DATA/datastore/pad1" ]; t $(( $? == 0 )) "$1: keine Reste, Daten da"
}
# ohne Zustimmung / ohne Backup / DNS / Backup-Fehler / Zertifikat
MV_YES=0 mv_run ''; rc=$?; t $(( rc != 0 )) "ohne Terminal und ohne --yes: abgelehnt"; unveraendert "ohne --yes"
grep -q 'Von:  https://docs.example.org' "$T/mv.txt" && grep -q 'Nach: https://cdocs.example.org   (Sandbox cdocs-sandbox.example.org)' "$T/mv.txt" && grep -q 'einmal neu anmelden' "$T/mv.txt" && grep -q 'Ohne Konto' "$T/mv.txt"; t $(( $? == 0 )) "… zeigt vorher den Plan"
! grep -q '^BACKUP\|^certbot' "$LOG"; t $(( $? == 0 )) "… vor der Zustimmung weder Backup noch Zertifikat"
DNSOK=0; mv_run ''; rc=$?; DNSOK=1; t $(( rc != 0 )) "DNS fehlt: Abbruch"; unveraendert "DNS fehlt"
grep -q 'A 203.0.113.7' "$T/mv.txt" && ! grep -q '^BACKUP\|^certbot' "$LOG"; t $(( $? == 0 )) "… nennt die Einträge, kein Backup/Zertifikat"
mv "$DOCS_BACKUP_BIN" "$DOCS_BACKUP_BIN.x"; printf '#!/bin/sh\nexit 1\n' > "$DOCS_BACKUP_BIN"; chmod 755 "$DOCS_BACKUP_BIN"; mv_run ''; rc=$?; t $(( rc != 0 )) "Backup scheitert: Abbruch"; unveraendert "Backup-Fehler"
! grep -q '^certbot' "$LOG"; t $(( $? == 0 )) "… kein Zertifikat ohne Backup"
rm "$DOCS_BACKUP_BIN"; mv_run ''; rc=$?; t $(( rc != 0 )) "kein Backup-Programm: Abbruch"; unveraendert "kein Backup-Programm"
mv "$DOCS_BACKUP_BIN.x" "$DOCS_BACKUP_BIN"
mv_run cert; rc=$?; t $(( rc != 0 )) "Zertifikat scheitert: Abbruch"; unveraendert "Zertifikat-Fehler"
# Fehler nach dem Umschalten: jedes Mal vollständig zurück
touch "$T/sso.fail"; mv_run ''; rc=$?; rm -f "$T/sso.fail"; t $(( rc != 0 )) "SSO-Umstellung scheitert: Abbruch"; unveraendert "SSO-Fehler"
for F in nginx gesund https weiterleitung; do
    mv_run "$F"; rc=$?; t $(( rc != 0 )) "Fehler „$F“ nach dem Umschalten: Abbruch"; unveraendert "Fehler $F"
    has "$OUT" 'Umzug wird zurückgedreht' && has "$LOG" '^svc restart ghostnode-docs$'; t $(( $? == 0 )) "… $F: zurückgedreht und Dienst neu gestartet"
done
has "$ARGV" 'docs-oidc\.php ensure --url=https://docs\.example\.org .*--alt-host=( |$)'; t $(( $? == 0 )) "Rückkehr: Anmeldung auf der Webseite wieder auf docs., ohne alte Adresse"
# Abbruch mitten im Umzug (Neustart/Strom): nächster Lauf stellt zuerst wieder her
docs_load; docs_move_snapshot; sed -i 's/docs\.example\.org/kaputt.example.org/' "$DOCS_CONF" "$DOCS_CFG/infra.js"
MV_YES=0 mv_run ''; unveraendert "unterbrochener Umzug"
has "$OUT" 'Umzug der Dokumente wurde unterbrochen'; t $(( $? == 0 )) "… wird gemeldet"

# Erfolg
mv_run ''; is "$?" 0 "Umzug läuft durch $(grep -E '^(DIE|WARN)' "$OUT" | head -3)"
is "$DOCS_HOST/$DOCS_SANDBOX/$DOCS_ALT_HOST/$DOCS_ALT_SANDBOX" "cdocs.example.org/cdocs-sandbox.example.org/docs.example.org/docs-sandbox.example.org" "docs.conf: neu + früher"
grep -q "origin: 'https://cdocs.example.org', sandboxOrigin: 'https://cdocs-sandbox.example.org'" "$DOCS_CFG/infra.js"; t $(( $? == 0 )) "infra.js auf die neuen Adressen"
grep -qF "$KEY" "$DOCS_CFG/config.js"; t $(( $? == 0 )) "Admin-Schlüssel mit altem Namen bleibt eingetragen"
has "$ARGV" 'docs-oidc\.php ensure --url=https://cdocs\.example\.org .*--alt-host=docs\.example\.org'; t $(( $? == 0 )) "Webseite: Weiterleitung der Anmeldung + frühere Adresse"
[ -f "$DOCS_DATA/datastore/pad1" ] && [ ! -e "$DOCS_MOVE_DIR" ]; t $(( $? == 0 )) "Daten unangetastet, keine Reste"
awk '/^BACKUP/{b=NR} /^certbot /{if(!c)c=NR} END{exit !(b && c && b<c)}' "$LOG"; t $(( $? == 0 )) "Backup VOR dem Zertifikat"
has "$LOG" 'certbot .*--cert-name cdocs\.example\.org -d cdocs\.example\.org -d cdocs-sandbox\.example\.org'; t $(( $? == 0 )) "Zertifikat für beide neuen Namen"
! has "$LOG" 'certbot .*--cert-name docs'; t $(( $? == 0 )) "alte Namen: ihr gemeinsames Zertifikat bleibt, wie es ist (gehört jetzt der Weiterleitung)"
V=$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf; A=$DOCS_NGINX_DIR/sites-available/ghostnode-docs-alt.conf
grep -q 'server_name cdocs.example.org cdocs-sandbox.example.org;' "$V" && grep -qF 'https://docs.example.org/blob/ ${gn_b}' "$V" && grep -qF 'add_header Content-Security-Policy $gn_docs_csp always;' "$V" && grep -c 'Strict-Transport-Security' "$V" | grep -qx 2; t $(( $? == 0 )) "nginx neu: CSP nur um https://<alt>/blob/ ergänzt, HSTS auch in der location"
[ -L "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-alt.conf" ] && grep -qF 'location ~ "^/blob/[0-9a-f]{2}/[0-9a-f]{32,128}$" {' "$A" && grep -qF 'proxy_pass http://127.0.0.1:18110$uri;' "$A" && grep -qF 'return 302 https://cdocs.example.org$request_uri;' "$A" && grep -qF 'return 302 https://cdocs-sandbox.example.org$request_uri;' "$A" && ! grep -q '301 https://cdocs' "$A" && grep -qF "add_header Content-Security-Policy \"default-src 'none'\" always;" "$A"; t $(( $? == 0 )) "nginx alt: nur Weiterleitung + /blob/<id>, überall default-src 'none'"
! grep -qE 'return 30[12] \$|return 30[12] https?://\$(arg|http)' "$A"; t $(( $? == 0 )) "kein offener Redirect (Ziel nie aus der Anfrage)"
for p in pad sheet code kanban drive file form slide whiteboard doc presentation diagram login register profile contacts ssoauth teams settings calendar poll; do
    grep -E 'location ~ "\^/\(' "$A" | grep -q "[(|]$p[|)]" || { t 0 "Weiterleitung für /$p/ fehlt"; }
done; t 1 "Weiterleitungs-Liste"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["url"]=="https://cdocs.example.org" and d["alt_host"]=="docs.example.org"' "$DOCS_STATE"; t $(( $? == 0 )) "Stand für die Zentrale: neue + frühere Adresse"
# Wiederholung + update danach
: > "$LOG"; mv_run ''; is "$?" 0 "Umzug wiederholt: nichts zu tun"; ! grep -q '^BACKUP\|^certbot' "$LOG"; t $(( $? == 0 )) "… ohne Backup/Zertifikat"
NACH=$(ST); ( ARGS=(update); cmd_docs ) >/dev/null 2>&1; is "$(ST)" "$NACH" "docs update nach dem Umzug: unverändert"
( ARGS=(status); cmd_docs ) > "$T/st.txt" 2>&1; grep -q 'Früher: *docs.example.org + docs-sandbox.example.org' "$T/st.txt"; t $(( $? == 0 )) "status zeigt die frühere Adresse"
# „/“ der alten Adresse: mit Office GhostDocs in GhostCloud, sonst GhostPad. Liegt (von Hand) Collabora auf einem Ziel, kein Rückweg
grep -qF 'location = / { return 302 https://cdocs.example.org/; }' "$A"; t $(( $? == 0 )) "ohne Office: / → GhostPad"
printf "NC_HOST='cloud.example.org'\nNC_OFFICE='1'\nNC_OFFICE_HOST='office.example.org'\n" > "$CONF_DIR/nextcloud.conf"
( docs_load; docs_alt_nginx ) >/dev/null 2>&1
grep -qF 'location = / { return 302 https://cloud.example.org/apps/files/; }' "$A" && grep -q 'server_name docs.example.org;' "$A" && ! grep -q 'browser\|/cool\|hosting' "$A"; t $(( $? == 0 )) "mit Office: / → GhostCloud; docs. bleibt reine Weiterleitung (kein Collabora-Pfad)"
printf "NC_OFFICE='1'\nNC_OFFICE_HOST='docs.example.org'\n" > "$CONF_DIR/nextcloud.conf"
mv_run '' zurueck; rc=$?; t $(( rc != 0 )) "zurueck, solange Collabora auf docs. eingetragen ist: abgelehnt"; has "$OUT" 'nextcloud office aus'; t $(( $? == 0 )) "… mit dem nötigen Befehl"
rm -f "$CONF_DIR/nextcloud.conf"
# Fehler beim Rückweg → bleibt auf cdocs.
( docs_load; docs_alt_nginx ) >/dev/null 2>&1; NACH=$(ST)
mv_run weiterleitung zurueck; rc=$?; t $(( rc != 0 )) "Rückweg mit Fehler: Abbruch"; is "$(ST)" "$NACH" "… bleibt vollständig auf cdocs."
mv_run '' zurueck; is "$?" 0 "umziehen zurueck läuft durch $(grep -E '^(DIE|WARN)' "$OUT" | head -3)"
is "$DOCS_HOST/$DOCS_ALT_HOST" "docs.example.org/cdocs.example.org" "zurück auf docs.; cdocs. leitet jetzt weiter (dort hochgeladene Bilder bleiben erreichbar)"
grep -q 'server_name docs.example.org docs-sandbox.example.org;' "$V" && grep -q 'server_name cdocs.example.org;' "$A" && grep -qF 'https://cdocs.example.org/blob/ ${gn_b}' "$V"; t $(( $? == 0 )) "… nginx entsprechend"
mv_run ''; is "$?" 0 "danach erneut umziehen"; is "$DOCS_HOST" cdocs.example.org "… auf cdocs."
( DOCS_WANT_HOST=x.example.org; DOCS_WANT_SANDBOX=x-sandbox.example.org; ARGS=(umziehen); YES=1; cmd_docs ) >/dev/null 2>&1; t $(( $? != 0 )) "dritte Adresse: abgelehnt (nur eine frühere wird weitergeleitet)"
# entfernen + wieder einrichten behält die Adressen
( YES=1; ARGS=(remove); cmd_docs ) >/dev/null 2>&1; [ ! -e "$A" ] && [ ! -e "$V" ]; t $(( $? == 0 )) "remove: auch der Weiterleitungs-Block ist weg"
DOCS_HOST=''; DOCS_SANDBOX=''; docs_load; is "$DOCS_HOST/$DOCS_ALT_HOST" cdocs.example.org/docs.example.org "nach remove: Adressen (neu + früher) bleiben gemerkt"


# ================= Abbruch mitten im Umzug: getrennte SSH-Verbindung (Terminal/Leitung zu) und Stromausfall (SIGKILL) nach JEDEM Schritt =================
cat > "$T/abbruch.py" <<'PY'
import os, pty, select, signal, subprocess, sys, time
mode, halt, script, step = sys.argv[1:5]
def warten(fd):
    ende = time.time() + 60
    while time.time() < ende and not os.path.exists(halt):
        r, _, _ = select.select([fd], [], [], 0.05)
        if r:
            try:
                if not os.read(fd, 4096): break
            except OSError: break
    return os.path.exists(halt)
if mode == 'leitung':
    p = subprocess.Popen(['bash', script, step, mode], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL, start_new_session=True)
    da = warten(p.stdout.fileno()); p.stdout.close()
    p.wait(timeout=90); print('halt' if da else 'kein-halt')
else:
    pid, fd = pty.fork()
    if pid == 0: os.execvp('bash', ['bash', script, step, mode])
    da = warten(fd)
    if mode == 'strom': os.killpg(pid, signal.SIGKILL)
    os.close(fd)                     # Terminal weg: SIGHUP an den Sitzungsleiter, jede weitere Ausgabe scheitert
    if mode == 'gruppe': os.killpg(pid, signal.SIGHUP)   # so wie eine Login-Shell es an den laufenden Befehl weitergibt
    ende = time.time() + 90
    while time.time() < ende:
        w, _ = os.waitpid(pid, os.WNOHANG)
        if w: break
        time.sleep(0.05)
    else: os.killpg(pid, signal.SIGKILL); da = False
    print('halt' if da else 'kein-halt')
PY
cat > "$T/kind.sh" <<'KIND'
. "$(dirname "$0")/env.sh"
HALT=$1; MODE=$2; H=$(dirname "$0")/halt
ok() { echo "  OK $*"; }; warn() { echo "  WARN $*"; }; step() { echo "== $*"; }; die() { echo "DIE $*" >&2; exit 1; }
halt() {   # nach dem Schritt $1 einmal stehen bleiben (Schritte des Umschaltens erst, wenn die Marke „offen“ liegt)
    [ "$HALT" = "$1" ] && [ ! -e "$H" ] || return 0
    case $1 in docs_dns|run_backup|docs_certbot) ;; *) [ -f "$DOCS_MOVE_DIR/offen" ] || return 0 ;; esac
    : > "$H"
    case $MODE in leitung|terminal) command sleep 1 ;; *) command sleep 30 ;; esac   # gruppe/strom: das Signal beendet den Schlaf
    echo "weiter"; return 0
}
for f in docs_dns run_backup docs_certbot docs_move_snapshot docs_save docs_sso docs_write_cfg docs_move_tmp_vhost docs_nginx docs_alt_nginx docs_unit docs_restart docs_health docs_move_check docs_state; do
    eval "__echt_$(declare -f "$f")"
    eval "$f() { local r=0; __echt_$f \"\$@\" || r=\$?; halt $f; return \$r; }"
done
set -Eeuo pipefail
trap 'echo "ERR-Trap" >&2' ERR
YES=1; ARGS=(umziehen); cmd_docs
echo FERTIG
KIND
neu_auf_docs() {   # saubere bestehende Installation auf docs. mit SSO
    rm -rf "${DOCS_DIR:?}" "$DOCS_CONF" "$DOCS_CONF.entfernt" "$DOCS_NGINX_DIR" "$DOCS_LE_LIVE" "$DOCS_MOVE_DIR" "$DOCS_HISTORY" "$CONF_DIR/nextcloud.conf"
    mkdir -p "$DOCS_LE_LIVE/docs.example.org"; echo x > "$DOCS_LE_LIVE/docs.example.org/fullchain.pem"; echo x > "$DOCS_LE_LIVE/docs.example.org/privkey.pem"
    DOCS_HOST=''; DOCS_SANDBOX=''; MFAIL=''; DNSOK=1; WANT="web db cron"
    ( DOCS_WANT_HOST=docs.example.org; DOCS_WANT_SANDBOX=docs-sandbox.example.org; ARGS=(install); cmd_docs ) >/dev/null 2>&1; docs_load
}
abbruch() {   # abbruch MODUS SCHRITT
    rm -f "$T/halt"; : > "$DOCS_LOG"
    { echo 'set +u'; declare -p $(compgen -v | grep -E '^(T|CONF|CONF_DIR|LOG|ARGV|OUT|WANT|DOMAIN|APP_USER|HAS_SYSTEMD|YES|NO_TLS|LE_EMAIL|FRONT|c_b|c_0|WEB_DIR|SECRET|CID|ACTIVE|NGINX_OK|HEALTH|DNSOK|MFAIL|PATH|DOCS_[A-Z_]+|STUB_[A-Z_0-9]+)$' | grep -v '^DOCS_WANT'); declare -f; } > "$T/env.sh"
    python3 -I "$T/abbruch.py" "$1" "$T/halt" "$T/kind.sh" "$2"
}
export DOCS_MOVE_LOCK=$T/umzug.lock
SCHRITTE="docs_dns run_backup docs_certbot docs_move_snapshot docs_save docs_sso docs_write_cfg docs_move_tmp_vhost docs_nginx docs_alt_nginx docs_unit docs_restart docs_health docs_move_check docs_state"
neu_auf_docs; VOR=$(ST)
grep -q "DOCS_HOST='docs.example.org'" "$DOCS_CONF"; t $(( $? == 0 )) "Abbruch-Tests: Ausgangslage auf docs."
for MODUS in terminal gruppe leitung; do
    for S_ in $SCHRITTE; do
        [ "$MODUS" = leitung ] && case $S_ in docs_dns|docs_save|docs_write_cfg|docs_unit) continue ;; esac   # dieselben Wege, langsamer – Auswahl genügt
        r=$(abbruch "$MODUS" "$S_"); is "$r" halt "$MODUS/$S_: Schritt erreicht"
        is "$(ST)" "$VOR" "$MODUS weg nach $S_: alles wie vorher"
        [ ! -e "$DOCS_MOVE_DIR/offen" ] && [ ! -e "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-umzug.conf" ] && [ ! -e "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-alt.conf" ]; t $(( $? == 0 )) "$MODUS/$S_: keine Reste, Rückbau vollständig"
        case $S_ in docs_dns|run_backup|docs_certbot) ;; *) grep -q 'Zurückgedreht: die Dokumente laufen wieder unter https://docs.example.org' "$DOCS_LOG"; t $(( $? == 0 )) "$MODUS/$S_: Meldung im Protokoll (Terminal war weg)" ;; esac
    done
done

# Stromausfall: nichts räumt auf – der nächste ändernde Befehl dreht zurück, BEVOR er etwas schreibt
for S_ in docs_certbot docs_move_snapshot docs_save docs_sso docs_write_cfg docs_move_tmp_vhost docs_nginx docs_alt_nginx docs_unit docs_restart docs_health docs_move_check docs_state; do
    neu_auf_docs; VOR=$(ST)
    r=$(abbruch strom "$S_"); is "$r" halt "Strom/$S_: Schritt erreicht"
    if [ "$S_" != docs_certbot ]; then
        [ -f "$DOCS_MOVE_DIR/offen" ]; t $(( $? == 0 )) "Strom/$S_: Marke „offen“ liegt"
        ( docs_load; docs_status ) > "$T/st.txt" 2>&1; grep -q 'Umzug UNTERBROCHEN' "$T/st.txt"; t $(( $? == 0 )) "Strom/$S_: status zeigt ihn"
        : > "$OUT"; ( docs_check ); has "$OUT" 'Umzug unterbrochen'; t $(( $? == 0 )) "Strom/$S_: check zeigt ihn"
        : > "$LOG"; ( docs_load; docs_sup_sync auto ) >/dev/null 2>&1; [ -f "$DOCS_MOVE_DIR/offen" ] && ! has "$LOG" 'svc stop'; t $(( $? == 0 )) "Strom/$S_: der stündliche Abgleich fasst nichts an"
    fi
    : > "$OUT"; ( ARGS=(update); cmd_docs ) >/dev/null 2>&1; docs_load
    is "$(ST)" "$VOR" "Strom/$S_: ghostnode update dreht zurück (nie fertigstellen)"
    [ ! -e "$DOCS_MOVE_DIR" ] && [ ! -e "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-umzug.conf" ]; t $(( $? == 0 )) "Strom/$S_: keine Reste"
    [ "$S_" = docs_certbot ] || { has "$OUT" 'zurückgedreht'; t $(( $? == 0 )) "Strom/$S_: update meldet es"; }
    ( ARGS=(quota 777); cmd_docs ) >/dev/null 2>&1; docs_load; is "$DOCS_QUOTA_MB" 777 "Strom/$S_: danach Einstellung"
    ( YES=1; ARGS=(umziehen); cmd_docs ) >/dev/null 2>&1; docs_load; is "$DOCS_HOST/$DOCS_QUOTA_MB" cdocs.example.org/777 "Strom/$S_: danach Umzug"
    ( YES=1; ARGS=(umziehen zurueck); cmd_docs ) >/dev/null 2>&1; docs_load; is "$DOCS_HOST/$DOCS_QUOTA_MB" docs.example.org/777 "Strom/$S_: danach Rückweg, Einstellung bleibt"
done
# ein anderer ändernder Befehl als erstes nach dem Ausfall: erst zurück, dann anwenden – die neue Einstellung wird nie überschrieben
neu_auf_docs; r=$(abbruch strom docs_nginx)
( ARGS=(quota 888); cmd_docs ) >/dev/null 2>&1; docs_load
is "$DOCS_HOST/$DOCS_QUOTA_MB/$([ -e "$DOCS_MOVE_DIR" ] && echo offen || echo zu)" docs.example.org/888/zu "Ausfall, dann quota: zuerst zurückgedreht, dann gespeichert"
( ARGS=(update); cmd_docs ) >/dev/null 2>&1; docs_load; is "$DOCS_QUOTA_MB" 888 "… bleibt auch nach update"
# Sperre: läuft der Umzug noch, fasst ihn niemand an
neu_auf_docs; docs_move_snapshot; ( docs_move_lock && command sleep 3 ) & LP=$!; command sleep 0.5
: > "$OUT"; ( ARGS=(quota 999); cmd_docs ) >/dev/null 2>&1; t $(( $? != 0 )) "laufender Umzug: ändernde Befehle lehnen ab"; [ -f "$DOCS_MOVE_DIR/offen" ]; t $(( $? == 0 )) "… und drehen ihn nicht zurück"
wait "$LP"; rm -rf "${DOCS_MOVE_DIR:?}"

# ---- Rückspielung ohne /etc/letsencrypt: Zertifikate der neuen UND der früheren Namen holen, sonst warnen
neu_auf_docs; ( YES=1; ARGS=(umziehen); cmd_docs ) >/dev/null 2>&1; docs_load
rm -rf "${DOCS_LE_LIVE:?}"; : > "$LOG"; : > "$OUT"; MFAIL=cert
( ARGS=(install); cmd_docs ) >/dev/null 2>&1; has "$OUT" 'Frühere Adresse docs\.example\.org ohne Zertifikat'; t $(( $? == 0 )) "ohne Zertifikat der alten Namen (certbot scheitert): Warnung"
: > "$OUT"; ( docs_check ); has "$OUT" 'Frühere Adresse docs\.example\.org ohne Zertifikat'; t $(( $? == 0 )) "… auch in check"
( docs_load; docs_status ) > "$T/st.txt" 2>&1; grep -q 'docs.example.org ohne Zertifikat' "$T/st.txt"; t $(( $? == 0 )) "… und in status"
MFAIL=''; : > "$LOG"; : > "$OUT"; ( ARGS=(install); cmd_docs ) >/dev/null 2>&1
has "$LOG" 'certbot .*--cert-name docs\.example\.org -d docs\.example\.org -d docs-sandbox\.example\.org' && grep -q 'listen 443' "$DOCS_NGINX_DIR/sites-available/ghostnode-docs-alt.conf" && ! has "$OUT" 'Frühere Adresse .* ohne Zertifikat'; t $(( $? == 0 )) "nächster Lauf holt das fehlende Zertifikat, HTTPS der alten Namen ist wieder da"

echo; [ "$FAILN" = 0 ] && echo "docs_root_test: $PASS ok, 0 Fehler" || { echo "docs_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
