#!/usr/bin/env python3
# erzeugt von ghostnode-root.sh – schreibt /var/lib/ghostnode/status.json und arbeitet Aufträge aus /var/lib/ghostnode/requests ab.
# Nur fest erlaubte Aufträge (Dienst neu starten, Backup, Update, Prüfung, Zertifikate, Wächter) – nie freie Befehle.
ROOT_SCRIPT = "@ROOT_SCRIPT@"
APP_GROUP = "@APP_USER@"
import json, os, re, sys, time, shutil, subprocess, glob, fcntl, grp, socket, hmac, hashlib, base64, struct, stat, ipaddress, tempfile
S = '/var/lib/ghostnode'; REQ = S + '/requests'; RES = S + '/results'
def path_trusted(p, kind='file', root_group_w=False):
    # S2: → (True|False, Grund). Gleiche Regel wie conf_source_ok in ghostnode-root.sh: Datei (bzw. Ordner), ihr Ordner, das Link-Ziel und
    # dessen Ordner gehören root (oder dem ausführenden Benutzer) und sind weder für Gruppe noch für Andere beschreibbar – sonst könnte ein
    # anderer Benutzer bestimmen, was der Agent als root ausführt oder wem er vertraut. root_group_w: Gruppen-Schreibrecht nur für die
    # Gruppe root erlaubt (wie gn_modul_ok für den Checkout des Root-Scripts).
    try:
        r = os.path.realpath(p)
        for x in (p, os.path.dirname(p) or '.', r, os.path.dirname(r)):
            st = os.stat(x)
            if st.st_uid not in (0, os.geteuid()) or st.st_mode & 0o002 or (st.st_mode & 0o020 and not (root_group_w and st.st_gid == 0)):
                return False, '%s ist unsicher (%s gehört uid %d, Rechte %o) – nur root darf ändern: chown root:root %s; chmod go-w %s' % (p, x, st.st_uid, st.st_mode & 0o7777, x, x)
        if not (stat.S_ISDIR if kind == 'dir' else stat.S_ISREG)(os.stat(r).st_mode): return False, '%s ist kein%s' % (p, ' Ordner' if kind == 'dir' else 'e normale Datei')
    except OSError as e: return False, '%s nicht prüfbar (%s)' % (p, e.strerror or e)
    return True, ''
def root_script_ok():
    # S2: der Agent führt ROOT_SCRIPT als root aus (Aufträge, Hintergrund-Läufe) – nur, wenn niemand außer root es ändern kann
    return path_trusted(ROOT_SCRIPT, 'file', True)
# 9.4: Aufträge, die den Server verändern, brauchen zusätzlich einen Server-Code (TOTP, RFC 6238) aus einem Schlüssel, den nur root
# lesen kann (/etc/ghostnode/agent-otp.key, eingerichtet mit „ghostnode agent-2fa“). Wer nur als Web-Benutzer Dateien schreiben
# kann, kommt damit nicht an root. Ohne eingerichteten Schlüssel werden diese Aufträge abgelehnt.
OTP_KEY = '/etc/ghostnode/agent-otp.key'; OTP_LAST = '/etc/ghostnode/.agent-otp-last'
# 9.5.3 (Besitzerin): wer Server-Aufträge geben darf, legt root fest – „ghostnode rootadmin <name>“ (eine Zeile je Webseiten-Benutzername).
SUPERUSERS = '/etc/ghostnode/superusers'
# 👑 Besitzerin (owner > superuser, Lead 2026-12-13): root trägt ihren Webseiten-Namen einmal ein („ghostnode rootadmin besitzerin NAME“,
# nur im Terminal – kein Auftrag schreibt diese Datei). Gleiche Prüfungen wie die RootAdmin-Liste (root, nicht für andere schreibbar, sicherer
# Ordner/Link); genau EIN Name, sonst niemand. Dieser Name gilt hier wie ein RootAdmin (Freigabe-Geräte gelten für ihn genauso).
OWNER_FILE = '/etc/ghostnode/besitzerin'
def owner_name():
    # → eingetragener Name (ohne „@“, klein) oder '' (fehlt, unsicher, leer oder mehr als ein Name)
    try: st = os.stat(OWNER_FILE)
    except OSError: return ''
    if st.st_uid != 0 or st.st_mode & 0o022 or not path_trusted(OWNER_FILE)[0]: return ''
    try: names = [l.strip().lstrip('@').lower() for l in open(OWNER_FILE, encoding='utf-8', errors='replace') if l.strip() and not l.lstrip().startswith('#')]
    except OSError: return ''
    return names[0] if len(names) == 1 and names[0] else ''
def superuser_ok(by):
    # → (True|False, Grund). Nur eingetragene RootAdmins (und die von root eingetragene Besitzerin) dürfen Aufträge geben; alle anderen Admins können nur schauen.
    if isinstance(by, str) and by.strip() and by.strip().lower() == owner_name(): return True, ''   # 👑 Besitzerin
    try: st = os.stat(SUPERUSERS)
    except FileNotFoundError: return False, 'Noch kein RootAdmin eingetragen – auf dem Server: ghostnode rootadmin @' + by
    if st.st_uid != 0 or st.st_mode & 0o022: return False, 'RootAdmin-Liste hat falsche Rechte (nur root darf schreiben).'
    ok, why = path_trusted(SUPERUSERS)   # S2: auch Ordner und Link-Ziel – sonst ließe sich die Liste austauschen
    if not ok: return False, 'RootAdmin-Liste: ' + why
    names = {l.strip().lstrip('@').lower() for l in open(SUPERUSERS) if l.strip() and not l.lstrip().startswith('#')}
    return (True, '') if by.strip().lower() in names else (False, 'Nur RootAdmins dürfen Server-Aufträge geben – auf dem Server: ghostnode rootadmin ' + by)
PLAIN = {'backup', 'check', 'watchdog', 'logs', 'backup_verify'}   # lesen/sichern/prüfen (Webseite: SV_PLAIN – ohne Zusatz-Bestätigung)
# Besitzerin, 2026-12-05: „Server-Code (ghostnode agent-2fa) nur für normale Admins – RootAdmin sind frei.“
#   RootAdmin (SUPERUSERS): jeder Auftrag ohne Server-Code (Passwort + 2FA für Zugänge/RootAdmin prüft die Webseite).
#   Alle anderen (Webseite: Recht system.manage): jeder Auftrag NUR mit eingerichtetem Schlüssel UND gültigem Server-Code – ohne
#   Schlüssel gar nicht; SUPERUSER_ONLY/su_only() auch mit Code nie. Der Agent entscheidet; die Webseite hat dieselbe Liste
#   (SV_SUPERUSER_ONLY/sv_superuser_only). Grenze: wer der Auftrag gibt („by“) und ob er system.manage hat, meldet die Webseite –
#   der Agent prüft selbst nur die RootAdmin-Liste (root) und den Server-Code (Schlüssel nur root).
SUPERUSER_ONLY = {'superuser_add', 'superuser_del', 'ssh_key_add', 'ssh_key_del', 'ssh_password', 'cloud_add', 'cloud_wipe',
                  'pel_local_login', 'mstdn_local_login', 'fw_open',   # Zugänge, RootAdmin, Ports öffnen
                  'dns_zone_add', 'dns_zone_del', 'dns_rr_add', 'dns_rr_del', 'dns_rr_edit', 'dns_takeover_on', 'dns_dnssec', 'dns_import',   # 🌐 DNS ändern
                  'dns_spiel_add',   # 🎮 Spiel-Adresse ohne Port (SRV + CNAME)
                  'dns_ext_add', 'dns_ext_del',   # 🌐 externe Sekundär-Nameserver (Zonenübertragung an fremde Server)
                  'speicher_bereich',   # 🗄 Zusatzspeicher: Bereiche auslagern/zurückholen (Daten ziehen um)
                  'matrix_bruecke'}   # 🔗 GhostChat ↔ Discord/Telegram: Brücke an/aus, Räume verbinden/trennen (Daten gehen an externe Anbieter)
def su_only(act, arg):
    # → True, wenn nur RootAdmins diesen Auftrag geben dürfen (auch abhängig vom Argument)
    if act in SUPERUSER_ONLY: return True
    p = arg.split(' ')
    if act == 'cloud_remove': return len(p) > 1 and p[1] == 'zugang'              # Zugang (+ SSH-Schlüssel) mit löschen
    if act == 'mstdn_quelle': return arg in ('original', 'ghostnode')               # Mastodon-Abbilder umschalten (Neubau/Neustart)
    if act == 'nc_tool': return nct_su_only(arg)                                    # ☁️ 2FA abschalten, Papierkorb/Versionen aller Konten leeren
    if act == 'ghostsky': return sky_su_only(arg)                                   # GhostSky: anlegen, entsperren, Handle ändern
    if act == 'dienst': return dst_su_only(arg)                                     # 🧩 Rollen, entsperren, freigeben, Registrierung/Föderation/Import an
    if act in ('fw_pelican', 'mail_server'): return arg == 'an'                     # Ports automatisch öffnen / Port 25 öffentlich
    if act == 'backup_plan':                                                        # kürzere Aufbewahrung (löscht ältere Archive)
        for tkn in p:
            m = re.fullmatch(r'tage=([0-9]{1,3})', tkn)
            if m:
                try: return int(m.group(1)) < backup_plan()[0]
                except Exception: return True
    return False
def admin_ok(act, arg, otp):
    # → (True|False, Grund) für Nicht-RootAdmin: nie SUPERUSER_ONLY, sonst nur mit eingerichtetem Schlüssel + gültigem Code
    if su_only(act, arg): return False, 'Das dürfen nur RootAdmins – auch mit Server-Code nicht (auf dem Server: ghostnode rootadmin @name).'
    if not os.path.exists(OTP_KEY): return False, 'Kein RootAdmin: Server-Aufträge gehen dann nur mit Server-Code, und der ist nicht eingerichtet – auf dem Server: ghostnode agent-2fa (oder ghostnode rootadmin @name).'
    return otp_check(otp)
# 🔐 Freigabe-Anfragen (Besitzerin, 2026-12-05; RootAdmin-Erweiterung: Lead). Ein RootAdmin bestätigt einen Auftrag auf seinem Handy/seiner Uhr
# (Admin-App, Schlüssel im Android Keystore, ECDSA P-256). Das Gerät signiert „gn-approve-v1\nAnfrage\nAuftrag-ID\nAuftrag\nArgument\nvon\ngültig bis“.
# Der Agent baut diesen Text selbst aus der Auftragsdatei nach und prüft die Signatur mit openssl gegen die öffentlichen Schlüssel in
# APPROVERS – diese Liste pflegt nur root („ghostnode freigabe geraet add <fingerabdruck>“, Ordner 0700 root, Dateien 0600 root, Dateiname =
# SHA-256 des SPKI). Die Webseite kann dort nie etwas eintragen. Jede Freigabe gilt einmal (APPROVALS_USED, nur root) und nur bis „gültig bis“
# (+ APPROVAL_GRACE, weil der Agent nur jede Minute läuft); länger als APPROVAL_MAX in die Zukunft wird abgelehnt.
#   normale Admins:  mit gültiger Freigabe ohne Server-Code – SUPERUSER_ONLY/su_only() auch mit Freigabe nie.
#   RootAdmin:       SUPERUSER_ONLY/su_only() nur mit gültiger Freigabe, sobald mindestens ein Gerät eingetragen ist (Liste kaputt → abgelehnt);
#                    alle anderen Aufträge weiter frei. Ohne eingetragene Geräte: wie bisher.
APPROVERS = '/etc/ghostnode/approvers'; APPROVALS_USED = '/etc/ghostnode/.freigabe-used'
APPROVAL_GRACE = 120; APPROVAL_MAX = 900
def approvers():
    # → ('aus', {}) | ('an', {fingerabdruck: pfad}) | ('fehler', Grund)
    try: st = os.lstat(APPROVERS)
    except FileNotFoundError: return 'aus', {}
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0 or st.st_mode & 0o077: return 'fehler', 'Freigabe-Ordner %s hat falsche Rechte (nur root, 0700).' % APPROVERS
    ok, why = path_trusted(APPROVERS, 'dir')   # S2: auch der übergeordnete Ordner (sonst ließe sich der ganze Freigabe-Ordner austauschen)
    if not ok: return 'fehler', 'Freigabe-Ordner: ' + why
    keys = {}
    for n in sorted(os.listdir(APPROVERS)):
        m = re.fullmatch(r'([0-9a-f]{64})\.pem', n)
        if not m: continue
        try: fs = os.lstat(APPROVERS + '/' + n)
        except OSError: continue
        if not stat.S_ISREG(fs.st_mode) or fs.st_uid != 0 or fs.st_mode & 0o077: return 'fehler', 'Freigabe-Schlüssel %s… hat falsche Rechte (nur root, 0600).' % n[:16]
        keys[m.group(1)] = APPROVERS + '/' + n
    return ('an', keys) if keys else ('aus', {})
def approvers_info():
    # für status.json: nur Fingerabdrücke (öffentlich) – nie Pfade oder Schlüssel
    st, k = approvers()
    return {'state': st, 'count': len(k) if st == 'an' else 0, 'fps': sorted(k) if st == 'an' else [], 'error': k if st == 'fehler' else ''}
def approval_text(arid, rid, act, arg, by, exp):
    return 'gn-approve-v1\n%s\n%s\n%s\n%s\n%s\n%d' % (arid, rid, act, arg, by, exp)
def approvals_used(now):
    try:
        d = json.load(open(APPROVALS_USED))
        return {k: v for k, v in d.items() if isinstance(v, int) and v + APPROVAL_GRACE + 60 >= now} if isinstance(d, dict) else {}
    except Exception: return {}
def approvals_mark(keys, exp, now):
    d = approvals_used(now)
    for k in keys: d[k] = int(exp)
    fd = os.open(APPROVALS_USED + '.tmp', os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600); os.write(fd, json.dumps(d).encode()); os.close(fd)
    os.replace(APPROVALS_USED + '.tmp', APPROVALS_USED)
def approval_check(a, rid, act, arg, by, now=None):
    # → (True|False, Grund/Hinweis). Prüft Form, Zeit, Liste von root, einmalige Verwendung, Schlüsseldatei = Fingerabdruck, Signatur.
    now = time.time() if now is None else now
    if not isinstance(a, dict): return False, 'Freigabe fehlt (Bestätigung in der Admin-App nötig).'
    arid, fp, sig, exp = str(a.get('rid', '')), str(a.get('key', '')), str(a.get('sig', '')), a.get('exp')
    if not re.fullmatch(r'[0-9a-f]{16}', arid) or not re.fullmatch(r'[0-9a-f]{64}', fp) or not isinstance(exp, int) or isinstance(exp, bool) \
            or not re.fullmatch(r'[A-Za-z0-9+/]{40,200}={0,2}', sig): return False, 'Freigabe ungültig (Form).'
    if now > exp + APPROVAL_GRACE: return False, 'Freigabe abgelaufen.'
    if exp > now + APPROVAL_MAX: return False, 'Freigabe gilt zu lange – abgelehnt.'
    st, keys = approvers()
    if st == 'fehler': return False, keys
    if fp not in keys: return False, 'Gerät %s… ist auf dem Server nicht als Freigabe-Gerät eingetragen (ghostnode freigabe geraet add).' % fp[:16]
    used = approvals_used(now)
    if arid in used or ('job:' + rid) in used: return False, 'Freigabe wurde schon benutzt.'
    try:
        der = subprocess.run(['openssl', 'pkey', '-pubin', '-in', keys[fp], '-outform', 'DER'], stdin=subprocess.DEVNULL, capture_output=True, timeout=20)
        if der.returncode != 0 or hashlib.sha256(der.stdout).hexdigest() != fp: return False, 'Schlüsseldatei passt nicht zum Fingerabdruck.'
        raw = base64.b64decode(sig, validate=True)
    except Exception: return False, 'Freigabe-Schlüssel nicht lesbar.'
    fd, sp = tempfile.mkstemp(prefix='gn-freigabe-', suffix='.sig')   # 0600; Signatur und Text nie auf der Kommandozeile
    try:
        os.write(fd, raw); os.close(fd)
        p = subprocess.run(['openssl', 'dgst', '-sha256', '-verify', keys[fp], '-signature', sp], input=approval_text(arid, rid, act, arg, by, exp).encode('utf-8'), capture_output=True, timeout=20)
    except Exception: return False, 'Signatur nicht prüfbar.'
    finally:
        try: os.unlink(sp)
        except OSError: pass
    if p.returncode != 0 or b'Verified OK' not in p.stdout: return False, 'Signatur der Freigabe ungültig.'
    approvals_mark([arid, 'job:' + rid], exp, now)   # vor dem Ausführen: auch nach einem Absturz nie zweimal
    return True, 'Freigabe von Gerät %s… (Anfrage %s)' % (fp[:16], arid)
# >>> gn-claude-agent: 🔌 Claude-Konnektor „Server-Aktionen“ (Webseite: inc/modules/mcpconn_aktionen.php; Tests: tools/tests/aktionen_root_test.sh).
# Aufträge, die die Webseite für Claude ablegt, tragen „via“: „claude“. Für sie gilt – zusätzlich zur Prüfung der Webseite – nur diese feste Liste:
#   lesen:   check, logs <Dienst>, tempo_status, mstdn_status, mstdn_quelle status          → nur, wenn „by“ ein RootAdmin ist (wie sonst)
#   ändern:  backup, update, restart:<Dienst>, mstdn_quelle original|ghostnode             → NUR mit gültiger Geräte-Freigabe (approval_check:
#            ECDSA-Signatur eines von root eingetragenen Freigabe-Geräts über genau diesen Auftrag), auch für RootAdmin – ohne eingetragene
#            Freigabe-Geräte gar nicht. Alles andere (Zugänge, Firewall, DNS, RootAdmin, Cloud …) lehnt der Agent für Claude immer ab.
# Grenze: „via“ setzt die Webseite. Eine übernommene Webseite könnte das Feld weglassen – sie ist dann so stark wie bisher (RootAdmin-Name),
# nie stärker. Der Gewinn: ein Fehler im Claude-Weg der Webseite führt nie zu einem ändernden Auftrag ohne Bestätigung auf dem Gerät.
CLAUDE_READ = {'check', 'logs', 'tempo_status', 'mstdn_status'}
CLAUDE_CHANGE = {'backup', 'update'}
def claude_kind(act, arg):
    # → 'lesen' | 'aendern' | None (für Claude nicht erlaubt)
    if act in CLAUDE_READ: return 'lesen'
    if act == 'mstdn_quelle': return 'lesen' if arg == 'status' else ('aendern' if arg in ('original', 'ghostnode') else None)
    if act in CLAUDE_CHANGE or (act.startswith('restart:') and act[8:] in SERVICES): return 'aendern'
    return None
def claude_job_allowed(act, arg, by, appr, rid):
    # → (True|False, Grund, Hinweis zur Freigabe)
    kind = claude_kind(act, arg)
    if kind is None: return False, 'Über Claude nicht erlaubt.', ''
    ok, why = superuser_ok(by)
    if not ok: return False, why, ''
    if kind == 'lesen': return True, '', ''
    if approvers()[0] != 'an': return False, 'Claude-Aufträge, die etwas ändern, brauchen ein eingetragenes Freigabe-Gerät (ghostnode freigabe geraet add).', ''
    ok, why = approval_check(appr, rid, act, arg, by)
    return ok, why, (why if ok else '')
# <<< gn-claude-agent
# >>> gn-update-agent: ⬆️ Update-Freigabe per Passkey (Besitzerin, 2026-12-08; Überarbeitung nach Sicherheits-Prüfung H1/H2/M1/M2/L1).
# Tests: tools/tests/updfreigabe_root_test.sh. Erster Weg bleibt: signierte Commits/Tags vom PC (update-signers). Zweiter Weg ohne PC:
#   Auftrag „update_commit <teil> <40-Hex-Commit>“ (teil webseite | mastodon) von der Webseite → der Agent prüft den Commit in SEINEM git (feste Zweige:
#   webseite → main, mastodon → ghostnode; auf dem Zweig, Nachfolger des installierten Stands) und legt ein Angebot als STATISCHE Datei auf die eigene
#   Freigabe-Seite https://freigabe.<DOMAIN>/ (nginx, nur statische Dateien von root, kein PHP – Block gn-freigabe). Die Seite zeigt genau diese Daten
#   (Commit, installierter Stand, Betreffzeilen aus dem git des Servers) und fragt den eigenen Update-Passkey (rpId = freigabe.<DOMAIN>) ab. Diese rpId
#   kann die Hauptseite nie benutzen (WebAuthn: rpId muss Suffix der Herkunft sein) – eine übernommene Webseite kann also keine Bestätigung erschleichen.
#   Die Antwort geht an einen reinen Ablage-Endpunkt der Webseite (freigabe-ablage.php, speichert nur); der Agent prüft sie SELBST:
#     clientDataJSON  type „webauthn.get“, challenge = die im Angebot (nur root kennt sie vorher), origin GENAU https://freigabe.<DOMAIN>, kein crossOrigin
#     authData        rpIdHash = SHA-256(freigabe.<DOMAIN>), Flags UP + UV, keine Schlüsseldaten (AT), Zähler streng steigend (bei root gespeichert)
#     Signatur        über authenticatorData ‖ SHA-256(clientDataJSON) mit dem Update-Passkey aus UPD_PASSKEYS (ES256, EdDSA, RS256 – openssl)
#     einmalig        Angebot wird nach einer Antwort oder nach Ablauf gelöscht; Anfrage + Auftrag in APPROVALS_USED
#     Not-Aus         nie, solange die Webseite Not-Aus meldet, der Stand nicht lesbar ist oder die Update-Sperre (UPD_LOCK, nur root löscht) steht;
#                     die Sperre setzt der Agent selbst, sobald er Not-Aus sieht („ghostnode freigabe sperre aus“ hebt sie auf)
#   Danach Einmal-Pin (UPD_PIN_DIR, 0600, ≤ 1 h) und „ghostnode update“ bzw. „mastodon forkupdate“; gn_git_update (gn-sec94) nimmt den Pin einmal.
#   Update-Passkeys entstehen nur auf der Freigabe-Seite („ghostnode freigabe passkey neu“): root legt eine Einmal-Registrierung (Nonce, 15 min) statisch ab,
#   die Seite zeigt den Fingerabdruck (SHA-256 des SPKI, im Browser selbst berechnet), root prüft die Antwort (upk_reg_check) und lässt im Terminal vergleichen.
# Gelesen (nur zur Orientierung, Code selbst geschrieben): W3C Web Authentication Level 2 – §5.4 PublicKeyCredentialCreationOptions, §5.8.1 Client Data,
# §6.1 Authenticator Data (rpIdHash, Flags UP/UV/AT/ED, signCount), §6.1.1 Signature Counter, §6.5 Attestation Object, §7.1 Registering a New Credential,
# §7.2 Verifying an Authentication Assertion, §13.4.6 (rpId-Suffix-Regel); RFC 8949 (CBOR), RFC 8152/9053 (COSE −7/−8/−257), RFC 5480/8410 (SPKI);
# OpenSSL-Handbuch zu „dgst -verify“ und „pkeyutl -verify -rawin“.
UPD_PASSKEYS = '/etc/ghostnode/update-passkeys'; UPD_COUNTS = '/etc/ghostnode/.update-passkey-counts'; UPD_LOCK = '/etc/ghostnode/update-sperre'
UPD_WEB = '/var/www/ghostnode-freigabe'                      # statische Freigabe-Seite (nur root schreibt; nginx liefert aus)
UPD_ANSWERS = S + '/upd-antworten'                           # Ablage der Webseite (freigabe-ablage.php) – Inhalt ist nie vertrauenswürdig
UPD_PENDING = S + '/upd-offen'; UPD_REG = S + '/upd-registrierung'   # nur root (0700)
UPD_PIN_DIR = S + '/update-pins'; UPD_INFO = S + '/update-info.json'; UPD_MARK = S + '/.update-info-tick'
UPD_OFFERS_PER_RUN = 2; UPD_TTL = 600; UPD_REG_TTL = 900; UPD_PIN_TTL = 3600; UPD_EVERY = 600
UPD_BRANCH = {'webseite': 'main', 'installer': 'main', 'mastodon': 'ghostnode'}   # M1: feste Zweige, nie der HEAD des Remotes
UPD_MSTDN_SRC = '/opt/ghostnode/mastodon-src'
UPD_LABEL = {'webseite': 'Webseite (mit Installer)', 'mastodon': 'Mastodon (GhostNode-Fork)'}
UPD_ALGS = {-7: 'ES256', -8: 'EdDSA', -257: 'RS256'}
UPD_DER_P256 = bytes.fromhex('3059301306072a8648ce3d020106082a8648ce3d030107034200')
UPD_DER_ED25519 = bytes.fromhex('302a300506032b6570032100')
UPD_OID_RSA = bytes.fromhex('06092a864886f70d010101')
UPD_DOM_RE = r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}'
def b64u(b): return base64.urlsafe_b64encode(b).decode().rstrip('=')
def b64u_dec(s, maxlen=12000):
    # base64url ohne Auffüllung (streng) → Bytes oder None
    if not isinstance(s, str) or len(s) > maxlen or not re.fullmatch(r'[A-Za-z0-9_-]*', s) or len(s) % 4 == 1: return None
    try: return base64.urlsafe_b64decode(s + '=' * (-len(s) % 4))
    except Exception: return None
def upd_arg(arg):
    # „webseite|mastodon <40 Hex>“ → (teil, sha) oder None – nie ein kurzer Commit
    m = re.fullmatch(r'(webseite|mastodon) ([0-9a-f]{40})', arg or '')
    return (m.group(1), m.group(2)) if m else None
def upd_domain():
    d = conf().get('DOMAIN', '').strip().lower()
    return d if re.fullmatch(UPD_DOM_RE, d) else ''
def upd_host(domain=None):
    d = upd_domain() if domain is None else domain
    return 'freigabe.' + d if d else ''
def upd_wfile(path, data, mode=0o600, gid=None):
    # atomar schreiben (keine Links), Rechte fest
    tmp = path + '.tmp'
    if os.path.lexists(tmp): os.unlink(tmp)
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode)
    os.write(fd, data if isinstance(data, bytes) else data.encode('utf-8')); os.close(fd)
    os.chmod(tmp, mode)
    if gid is not None: os.chown(tmp, 0, gid)
    os.replace(tmp, path)
def upd_rdir(p, mode=0o700):
    # Ordner nur für root (anlegen, wenn fehlt) → True, wenn sicher
    try: st = os.lstat(p)
    except FileNotFoundError:
        os.mkdir(p, mode); st = os.lstat(p)
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0: return False
    m = stat.S_IMODE(st.st_mode)
    if mode == 0o711:   # a/ und r/ der Freigabe-Seite: nur von 0755 auf 0711 verschärfen (nicht auflistbar), Schreibrechte für andere → unsicher
        if m & 0o022: return False
        if m != 0o711: os.chmod(p, 0o711)
        return True
    return not m & 0o077   # Ordner nur für root (0700): falsche Rechte werden nie repariert, sondern abgelehnt
def upd_rjson(p, maxlen=65536, root=True):
    # kleine JSON-Datei ohne Links lesen → dict oder None; root=True: nur Dateien, die root gehören (Antworten der Webseite: root=False)
    try:
        fd = os.open(p, os.O_RDONLY | os.O_NOFOLLOW | getattr(os, 'O_NONBLOCK', 0)); st = os.fstat(fd)
        raw = os.read(fd, maxlen + 1) if stat.S_ISREG(st.st_mode) and (not root or (st.st_uid == 0 and not st.st_mode & 0o022)) else b''; os.close(fd)
        if not raw or len(raw) > maxlen: return None
        d = json.loads(raw.decode('utf-8'))
        return d if isinstance(d, dict) else None
    except Exception: return None
def upd_take(p, maxlen=16384):
    # Antwort der Webseite lesen und sofort löschen (gilt höchstens einmal)
    d = upd_rjson(p, maxlen, root=False)
    try: os.unlink(p)
    except OSError: pass
    return d
def upd_passkeys():
    # → ('aus', {}) | ('an', {fingerabdruck: {'pem', 'alg', 'cred', 'rp'}}) | ('fehler', Grund) – Regeln wie approvers()
    try: st = os.lstat(UPD_PASSKEYS)
    except FileNotFoundError: return 'aus', {}
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0 or st.st_mode & 0o077: return 'fehler', 'Passkey-Ordner %s hat falsche Rechte (nur root, 0700).' % UPD_PASSKEYS
    ok, why = path_trusted(UPD_PASSKEYS, 'dir')
    if not ok: return 'fehler', 'Passkey-Ordner: ' + why
    keys = {}
    for n in sorted(os.listdir(UPD_PASSKEYS)):
        m = re.fullmatch(r'([0-9a-f]{64})\.pem', n)
        if not m: continue
        fp = m.group(1); c = {}
        for suf in ('.pem', '.conf'):
            try: fs = os.lstat(UPD_PASSKEYS + '/' + fp + suf)
            except OSError: return 'fehler', 'Passkey %s…: %s fehlt.' % (fp[:16], suf)
            if not stat.S_ISREG(fs.st_mode) or fs.st_uid != 0 or fs.st_mode & 0o077: return 'fehler', 'Passkey %s… hat falsche Rechte (nur root, 0600).' % fp[:16]
        try:
            for l in open(UPD_PASSKEYS + '/' + fp + '.conf', encoding='ascii').read(4096).splitlines():
                k, _, v = l.partition('=')
                if k in ('alg', 'cred', 'rp') and k not in c: c[k] = v.strip()
        except (OSError, UnicodeDecodeError): return 'fehler', 'Passkey %s…: Angaben nicht lesbar.' % fp[:16]
        cred = b64u_dec(c.get('cred', ''), 1400)
        try: alg = int(c.get('alg', ''))
        except ValueError: alg = 0
        if alg not in UPD_ALGS or not cred or not re.fullmatch(UPD_DOM_RE, c.get('rp', '')): return 'fehler', 'Passkey %s…: Angaben unvollständig.' % fp[:16]
        keys[fp] = {'pem': UPD_PASSKEYS + '/' + fp + '.pem', 'alg': alg, 'cred': cred, 'rp': c['rp']}
    return ('an', keys) if keys else ('aus', {})
def upd_text(arid, rid, teil, sha, exp):
    return 'gn-update-v2\n%s\n%s\n%s\n%s\n%d' % (arid, rid, teil, sha, exp)
def upd_counts():
    try:
        d = json.load(open(UPD_COUNTS))
        return {k: v for k, v in d.items() if re.fullmatch(r'[0-9a-f]{64}', k) and isinstance(v, int) and not isinstance(v, bool) and 0 <= v < 2 ** 32} if isinstance(d, dict) else {}
    except Exception: return {}
def upd_counts_set(fp, n):
    d = upd_counts(); d[fp] = int(n); upd_wfile(UPD_COUNTS, json.dumps(d))
def upd_key_type_ok(alg, der):
    if alg == -7: return len(der) == 91 and der.startswith(UPD_DER_P256)
    if alg == -8: return len(der) == 44 and der.startswith(UPD_DER_ED25519)
    return alg == -257 and UPD_OID_RSA in der[:40] and 290 <= len(der) <= 560   # RSA 2048–4096 Bit
def upd_sig_ok(pem, alg, data, sig):
    # Signatur mit openssl prüfen – Daten und Signatur nur in Dateien (eigener Ordner 0700), nie auf der Kommandozeile
    d = tempfile.mkdtemp(prefix='gn-upd-')
    try:
        with open(d + '/d', 'wb') as f: f.write(data)
        with open(d + '/s', 'wb') as f: f.write(sig)
        if alg == -8:
            p = subprocess.run(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', pem, '-rawin', '-in', d + '/d', '-sigfile', d + '/s'], stdin=subprocess.DEVNULL, capture_output=True, timeout=20)
            return p.returncode == 0 and b'Signature Verified Successfully' in p.stdout
        p = subprocess.run(['openssl', 'dgst', '-sha256', '-verify', pem, '-signature', d + '/s', d + '/d'], stdin=subprocess.DEVNULL, capture_output=True, timeout=20)
        return p.returncode == 0 and b'Verified OK' in p.stdout
    except Exception: return False
    finally: shutil.rmtree(d, ignore_errors=True)
def upd_client_data(cdj, typ, challenge, origin):
    # §5.8.1 → (True, '') | (False, Grund)
    try: c = json.loads(cdj.decode('utf-8'))
    except Exception: return False, 'clientDataJSON ungültig.'
    if not isinstance(c, dict) or c.get('type') != typ: return False, 'Falscher Vorgang (type).'
    ch = b64u_dec(c.get('challenge'), 100)
    if ch is None or not hmac.compare_digest(ch, challenge): return False, 'Challenge passt nicht zu diesem Vorgang.'
    if c.get('origin') != origin: return False, 'Falsche Herkunft (origin) – nur %s.' % origin
    if c.get('crossOrigin') not in (None, False) or 'topOrigin' in c: return False, 'Eingebettete Bestätigung (crossOrigin) nicht erlaubt.'
    return True, ''
# ---- Not-Aus (M2): Webseite fragen (nur lesen, als Web-Benutzer) + eigene Sperre, die nur root löscht
UPD_WEB_STATE = []   # Zwischenspeicher je Lauf: eine PHP-Abfrage liefert Not-Aus UND Wartung (auch für das Anmeldebild, safety.json)
def upd_web_state():
    # → {'panik': bool, 'wartung': bool} | None (nicht lesbar) – nur lesen, als Web-Benutzer, höchstens einmal je Agent-Lauf
    if UPD_WEB_STATE: return UPD_WEB_STATE[0]
    web = conf().get('WEB_DIR', '/var/www/ghostnode'); res = None
    if os.path.isfile(web + '/inc/core/common.php'):
        code = ('chdir(getenv("GN_UI_WEB")); $_SERVER["REMOTE_ADDR"] = "127.0.0.1"; require_once "inc/core/common.php"; require_once "inc/core/site.php";'
                ' echo json_encode(["panik" => setting("discord_nsfw_off", "") === "1", "wartung" => setting("maintenance", "0") === "1"]);')
        try:
            p = subprocess.run(['runuser', '-u', APP_GROUP, '--', 'timeout', '10', 'php', '-d', 'display_errors=0', '-r', code], env={'PATH': '/usr/local/bin:/usr/bin:/bin', 'GN_UI_WEB': web},
                               stdin=subprocess.DEVNULL, capture_output=True, timeout=20)
            j = json.loads(p.stdout.decode('utf-8', 'replace')[:200])
            if isinstance(j, dict) and isinstance(j.get('panik'), bool) and isinstance(j.get('wartung'), bool): res = {'panik': j['panik'], 'wartung': j['wartung']}
        except Exception: res = None
    UPD_WEB_STATE.append(res)
    return res
def upd_web_panic():
    # → True | False | None (nicht lesbar)
    st = upd_web_state()
    return st['panik'] if st else None
def upd_latch(why):
    try: upd_wfile(UPD_LOCK, '%d %s\n' % (int(time.time()), why))
    except OSError: pass
def upd_blocked():
    # → (True, Grund) | (False, '') – nie während Not-Aus; einmal gesehener Not-Aus bleibt als Sperre, bis root sie aufhebt
    if os.path.lexists(UPD_LOCK): return True, 'Update-Sperre ist an (Not-Aus wurde gesehen oder von root gesetzt) – aufheben nur als root: ghostnode freigabe sperre aus'
    pan = upd_web_panic()
    if pan is None: return True, 'Not-Aus-Stand der Webseite ist nicht lesbar – Update-Freigaben bleiben gesperrt (signierte Updates gehen weiter).'
    if pan: upd_latch('Not-Aus der Webseite'); return True, 'Not-Aus ist an – Update-Freigaben gesperrt (danach als root: ghostnode freigabe sperre aus).'
    return False, ''
def upd_panic_tick():
    # jede Minute (nur wenn Update-Passkeys eingetragen sind): Not-Aus der Webseite gesehen → Sperre setzen
    if upd_passkeys()[0] != 'an' or os.path.lexists(UPD_LOCK): return False
    if upd_web_panic() is True: upd_latch('Not-Aus der Webseite'); return True
    return False
# ---- git: feste Zweige, nur vorwärts
def upd_git(d, *a, t=30):
    return sh(['git', '-c', 'safe.directory=' + d, '-C', d] + list(a), t)
def upd_dir(teil):
    return conf().get('WEB_DIR', '/var/www/ghostnode') if teil == 'webseite' else UPD_MSTDN_SRC
UPD_MAX_COMMITS = 200   # M-A: mehr neue Commits → kein Angebot (in kleineren Schritten oder signiertes Tag vom PC)
UPD_ROOT_PATHS = {'webseite': ('server/',), 'mastodon': ('Dockerfile', 'streaming/Dockerfile', '.dockerignore', 'docker-compose')}   # als root ausgeführt/gebaut
UPD_SIGNERS = '/etc/ghostnode/update-signers'; UPD_GPG_KEYS = '/etc/ghostnode/update-keys.asc'; UPD_GNUPG = '/etc/ghostnode/gnupg'
def upd_clean(t):
    # Steuer- und Formatzeichen entfernen (\x00–\x1f, \x7f, Bidi U+202A–202E/U+2066–2069, U+200B–200F, U+FEFF …) → (Text, verändert?)
    import unicodedata
    c = ''.join(ch for ch in t if unicodedata.category(ch) not in ('Cc', 'Cf', 'Co', 'Cs', 'Zl', 'Zp'))
    return c, c != t
UPD_DATE_RE = re.compile(r'\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)')   # git %cI: „+00:00“ (bis 2.4x) oder „Z“ (neuere git-Versionen) bei UTC
UPD_TAGS_PER_COMMIT = 5; UPD_OFFER_BUDGET = 60   # höchstens 5 Tags je Commit prüfen; ein Angebot darf höchstens 60 s Prüfzeit kosten
UPD_TAG_RE = re.compile(r'[A-Za-z0-9._][A-Za-z0-9._/-]{0,99}')   # wie git_signed_target: nie mit „-“ am Anfang (sonst Option, z. B. „--help“ → rc 0)
def upd_gitout(d, *a, t=30):
    # git nur mit stdout (stderr nie in die ausgewerteten Daten), Bytes → Text mit Ersatzzeichen; → (rc, Text, ersetzt?)
    try:
        p = subprocess.run(['git', '-c', 'safe.directory=' + d, '-C', d] + list(a), stdin=subprocess.DEVNULL, capture_output=True, timeout=t)
        o = p.stdout.decode('utf-8', 'replace')
        return p.returncode, o, '\ufffd' in o
    except Exception: return 1, '', False
def upd_signed(d, c):
    # gleiche Regel wie git_signed_target (Block gn-sec94): Commit oder ein Tag darauf mit Schlüssel aus update-signers/update-keys.asc.
    # Nie ein Name vom Remote als Option: c ist ein geprüfter 40-Hex-Commit, Tags nur mit sicherem Namen und als „refs/tags/NAME“, höchstens 5 je Commit.
    if not re.fullmatch(r'[0-9a-f]{40}', c or ''): return False
    if not any(os.path.isfile(f) and os.path.getsize(f) > 0 for f in (UPD_SIGNERS, UPD_GPG_KEYS)): return False
    g = ['git', '-c', 'safe.directory=' + d, '-c', 'gpg.ssh.allowedSignersFile=' + UPD_SIGNERS, '-C', d]
    env = dict(os.environ, GNUPGHOME=UPD_GNUPG)
    run = lambda *a: subprocess.run(g + list(a), env=env, stdin=subprocess.DEVNULL, capture_output=True, timeout=30)
    try:
        if run('verify-commit', c).returncode == 0: return True
        n = 0
        for t in run('tag', '--points-at', c).stdout.decode('utf-8', 'replace').split('\n'):
            if not UPD_TAG_RE.fullmatch(t) or '..' in t or t.endswith('/') or t.endswith('.lock'): continue
            n += 1
            if n > UPD_TAGS_PER_COMMIT: break
            if run('verify-tag', 'refs/tags/' + t).returncode == 0: return True
    except Exception: pass
    return False
def upd_commits(d, teil, base, top, detail=UPD_MAX_COMMITS, strict=True, budget=UPD_OFFER_BUDGET):
    # M-A: ALLE Commits base..top (nicht nur erste Eltern) → (True, info) | (False, Grund). Je Commit: Autor, Committer, Merge, signiert, bereinigter Betreff.
    # Ein unlesbarer Datensatz lehnt das Angebot ab (nie still überspringen); mehr als UPD_MAX_COMMITS → abgelehnt (strict); mehr als „budget“ Sekunden → abgelehnt.
    if not re.fullmatch(r'[0-9a-f]{40}', base or '') or not re.fullmatch(r'[0-9a-f]{40}', top or ''): return False, 'Commit-Liste nicht lesbar.'
    until = time.monotonic() + budget
    rc, n, _ = upd_gitout(d, 'rev-list', '--count', '--end-of-options', '%s..%s' % (base, top))
    if rc or not n.strip().isdigit(): return False, 'Commit-Liste nicht lesbar.'
    total = int(n.strip())
    if strict and total > UPD_MAX_COMMITS: return False, 'Zu viele neue Commits (%d, höchstens %d) – bitte in kleineren Schritten freigeben oder ein signiertes Tag vom PC setzen.' % (total, UPD_MAX_COMMITS)
    rc, o, _ = upd_gitout(d, 'rev-list', '--max-count=%d' % max(1, detail), '--end-of-options', '%s..%s' % (base, top))
    shas = o.split()
    if rc or len(shas) != min(total, max(1, detail)) or not all(re.fullmatch(r'[0-9a-f]{40}', x) for x in shas): return False, 'Commit-Liste nicht lesbar.'
    out = {'commits': [], 'ahead': total, 'merges': 0, 'root_paths': [], 'root_more': 0}
    for c in shas:
        if time.monotonic() > until: return False, 'Zu viele Prüfungen für ein Angebot (über %d s) – bitte in kleineren Schritten freigeben.' % budget
        rc, o, bad = upd_gitout(d, 'show', '-s', '--format=%H%n%P%n%an%n%ae%n%cn%n%ce%n%cI%n%s', '--end-of-options', c)
        f = o.split('\n')
        if rc or len(f) != 9 or f[8] != '' or f[0] != c or not re.fullmatch(r'(?:[0-9a-f]{40}(?: [0-9a-f]{40})*)?', f[1]) or not UPD_DATE_RE.fullmatch(f[6]):
            return False, 'Commit %s ist nicht lesbar – Angebot abgelehnt.' % c[:12]
        fixed = bad; vals = []
        for v in (f[2], f[3], f[4], f[5], f[7]):
            cv, ch = upd_clean(v); vals.append(cv[:160]); fixed = fixed or ch or '\ufffd' in v
        merge = len(f[1].split()) > 1
        out['merges'] += merge
        out['commits'].append({'sha': c, 'date': f[6], 'subject': vals[4], 'author': '%s <%s>' % (vals[0], vals[1]), 'committer': '%s <%s>' % (vals[2], vals[3]),
                               'merge': merge, 'signiert': upd_signed(d, c), 'bereinigt': fixed})
    if time.monotonic() > until: return False, 'Zu viele Prüfungen für ein Angebot (über %d s) – bitte in kleineren Schritten freigeben.' % budget
    rc, o, _ = upd_gitout(d, 'diff', '--name-only', '-z', '--end-of-options', base, top)
    if rc: return False, 'Geänderte Dateien nicht lesbar.'
    hits = [p for p in o.split('\0') if p and any(p == r or p.startswith(r) for r in UPD_ROOT_PATHS.get(teil, ()))]
    out['root_paths'] = [upd_clean(p)[0][:200] for p in hits[:30]]; out['root_more'] = max(0, len(hits) - 30)
    return True, out
def upd_repo_info(d, br, fetch=True, upto=None, teil='webseite', strict=False, detail=20):
    # Stand eines Checkouts: installierter Commit, neuester auf dem Zweig (oder bis „upto“), neue Commits (alle, nicht nur erste Eltern) – nur lesen + git fetch
    if not os.path.isdir(d + '/.git'): return None
    out = {'branch': br, 'installed': '', 'remote': '', 'commits': [], 'ahead': 0, 'merges': 0, 'root_paths': [], 'root_more': 0, 'error': ''}
    if fetch:
        rc, o = upd_git(d, 'fetch', '-q', 'origin', '+refs/heads/%s:refs/remotes/origin/%s' % (br, br), t=90)
        if rc: out['error'] = 'git fetch fehlgeschlagen'
    rc, h, _ = upd_gitout(d, 'rev-parse', '-q', '--verify', 'HEAD^{commit}')
    rc2, r, _ = upd_gitout(d, 'rev-parse', '-q', '--verify', 'refs/remotes/origin/%s^{commit}' % br)
    h, r = h.strip(), r.strip()
    if rc == 0 and re.fullmatch(r'[0-9a-f]{40}', h): out['installed'] = h
    if rc2 == 0 and re.fullmatch(r'[0-9a-f]{40}', r): out['remote'] = r
    top = upto or out['remote']
    if out['installed'] and top and out['installed'] != top:
        if upd_git(d, 'merge-base', '--is-ancestor', '--end-of-options', out['installed'], top)[0] != 0: out['error'] = 'kein Nachfolger des installierten Stands'
        else:
            ok, ci = upd_commits(d, teil, out['installed'], top, detail, strict)
            if ok: out.update(ci)
            else: out['error'] = ci
    return out
def upd_target(teil, sha, fetch=True):
    # → (True, info) | (False, Grund): Commit existiert nach dem Abruf, liegt auf dem festen Zweig und ist ein echter Nachfolger des installierten Stands
    d, br = upd_dir(teil), UPD_BRANCH[teil]
    info = upd_repo_info(d, br, fetch, teil=teil)
    if info is None: return False, 'Kein git-Checkout für %s (%s).' % (teil, d)
    if info['error'] == 'git fetch fehlgeschlagen': return False, 'git fetch fehlgeschlagen (Zweig %s).' % br
    if not re.fullmatch(r'[0-9a-f]{40}', sha) or upd_git(d, 'cat-file', '-e', '--end-of-options', sha + '^{commit}')[0] != 0: return False, 'Commit %s gibt es nach dem Abruf nicht.' % sha[:12]
    if not info['remote'] or upd_git(d, 'merge-base', '--is-ancestor', '--end-of-options', sha, info['remote'])[0] != 0: return False, 'Commit %s liegt nicht auf dem Zweig %s.' % (sha[:12], br)
    if not info['installed'] or sha == info['installed'] or upd_git(d, 'merge-base', '--is-ancestor', '--end-of-options', info['installed'], sha)[0] != 0:
        return False, 'Commit %s ist kein Nachfolger des installierten Stands (nie zurück, nie seitwärts).' % sha[:12]
    info = upd_repo_info(d, br, False, sha, teil, True, UPD_MAX_COMMITS)
    if info['error']: return False, info['error']
    return True, info
# ---- Angebot auf der Freigabe-Seite
def upd_result(job, d, gid):
    res = RES + '/' + job + '.json'
    with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
    os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
def upd_reject(job, arid, arg, by, why, gid, state='abgelehnt'):
    log('abgelehnt update_commit von %s: %s' % (by, why))
    upd_result(job, {'id': job, 'action': 'update_commit', 'arg': arg[:100], 'by': by, 'started': int(time.time()), 'finished': int(time.time()), 'rc': 1, 'state': state, 'out': why, 'rid': arid}, gid)
def upd_offer(r, job, arg, by, gid, now=None, fetch=True):
    # Auftrag „update_commit“ von der Webseite → prüfen und als Angebot auf die Freigabe-Seite legen (noch nichts ausführen)
    now = int(time.time() if now is None else now)
    arid = str(r.get('rid', '')) if re.fullmatch(r'[0-9a-f]{16}', str(r.get('rid', ''))) else job
    ok, why = superuser_ok(by)
    if ok:
        b, bw = upd_blocked()
        if b: ok, why = False, bw
    p = upd_arg(arg); dom = upd_domain(); st, keys = upd_passkeys()
    if ok and p is None: ok, why = False, 'Ungültige Angabe (teil + vollständiger 40-stelliger Commit).'
    if ok and not dom: ok, why = False, 'DOMAIN fehlt in /etc/ghostnode/setup.conf.'
    if ok and st != 'an': ok, why = False, keys if st == 'fehler' else 'Kein Update-Passkey eingetragen (als root: ghostnode freigabe passkey neu).'
    if ok and not os.path.isfile(UPD_WEB + '/index.html'): ok, why = False, 'Freigabe-Seite https://%s fehlt (ghostnode update; DNS für %s nötig).' % (upd_host(dom), upd_host(dom))
    if ok and p[0] == 'mastodon':
        try: m = json.load(open(S + '/mastodon.json'))
        except Exception: m = {}
        if not (isinstance(m, dict) and m.get('installed') and m.get('source') == 'ghostnode'): ok, why = False, 'Mastodon läuft nicht mit dem GhostNode-Fork.'
    if ok and not upd_rdir(UPD_PENDING): ok, why = False, 'Ordner %s ist nicht sicher.' % UPD_PENDING
    if ok and os.path.lexists(UPD_PENDING + '/' + arid + '.json'): ok, why = False, 'Diese Anfrage wurde schon angeboten.'
    if ok:
        ok, info = upd_target(p[0], p[1], fetch)
        if not ok: why = info
    if not ok: return upd_reject(job, arid, arg, by, why, gid)
    exp = now + UPD_TTL; nonce = os.urandom(32)
    ch = hashlib.sha256((upd_text(arid, job, p[0], p[1], exp) + '\n' + nonce.hex()).encode()).digest()
    host = upd_host(dom)
    pend = {'rid': arid, 'job': job, 'teil': p[0], 'sha': p[1], 'installed': info['installed'], 'exp': exp, 'challenge': b64u(ch), 'by': by, 'via': 'claude' if r.get('via') == 'claude' else ''}
    page = {'v': 1, 'art': 'freigabe', 'rid': arid, 'teil': p[0], 'label': UPD_LABEL[p[0]], 'container_hinweis': p[0] == 'mastodon', 'sha': p[1], 'installed': info['installed'], 'branch': info['branch'],
            'commits': info['commits'], 'ahead': info['ahead'], 'merges': info['merges'], 'root_paths': info['root_paths'], 'root_more': info['root_more'], 'exp': exp, 'challenge': b64u(ch), 'rp': host,
            'creds': [b64u(v['cred']) for v in keys.values()], 'post': 'https://%s/freigabe-ablage.php' % dom}
    try:
        upd_wfile(UPD_PENDING + '/' + arid + '.json', json.dumps(pend))
        if not upd_rdir(UPD_WEB + '/a', 0o711): raise OSError('Ordner a/ der Freigabe-Seite ist nicht sicher')
        upd_wfile(UPD_WEB + '/a/' + arid + '.json', json.dumps(page, ensure_ascii=False), 0o644)
    except OSError as e: return upd_reject(job, arid, arg, by, 'Angebot nicht ablegbar: %s' % e, gid, 'Fehler')
    url = 'https://%s/#a=%s' % (host, arid)
    log('angeboten update_commit %s von %s: %s' % (arg, by, url))
    upd_result(job, {'id': job, 'action': 'update_commit', 'arg': arg[:100], 'by': by, 'started': now, 'state': 'läuft', 'rid': arid, 'link': url, 'exp': exp,
                     'out': 'Wartet auf die Bestätigung mit dem Update-Passkey: %s (gültig bis %s)' % (url, time.strftime('%H:%M', time.localtime(exp)))}, gid)
def upd_cleanup(arid):
    for f in (UPD_PENDING + '/' + arid + '.json', UPD_WEB + '/a/' + arid + '.json', UPD_ANSWERS + '/a-' + arid + '.json'):
        try: os.unlink(f)
        except OSError: pass
def upd_assert_check(pend, ans, now=None, domain=None):
    # → (True, Hinweis) | (False, Grund). W3C WebAuthn §7.2 für die Antwort der Freigabe-Seite (Herkunft GENAU https://freigabe.<DOMAIN>).
    now = time.time() if now is None else now
    domain = upd_domain() if domain is None else domain
    host = upd_host(domain)
    if not host: return False, 'DOMAIN fehlt in /etc/ghostnode/setup.conf.'
    if not isinstance(ans, dict): return False, 'Antwort fehlt oder ist unlesbar.'
    if now > int(pend['exp']) + APPROVAL_GRACE: return False, 'Freigabe abgelaufen.'
    cid, cdj, ad, sig = b64u_dec(ans.get('id'), 1400), b64u_dec(ans.get('cdj'), 11000), b64u_dec(ans.get('ad'), 2000), b64u_dec(ans.get('sig'), 1400)
    if not cid or not cdj or not ad or not sig: return False, 'Antwort ungültig (Form).'
    st, keys = upd_passkeys()
    if st == 'fehler': return False, keys
    fp = next((f for f, v in keys.items() if hmac.compare_digest(v['cred'], cid)), None) if st == 'an' else None
    if fp is None: return False, 'Dieser Passkey ist auf dem Server nicht als Update-Passkey eingetragen.'
    k = keys[fp]
    if k['rp'] != host: return False, 'Update-Passkey gehört nicht zu %s (rpId).' % host   # L1: genau freigabe.<DOMAIN>
    used = approvals_used(now)
    if ('upd:' + pend['rid']) in used or ('job:' + pend['job']) in used: return False, 'Freigabe wurde schon benutzt.'
    try:
        der = subprocess.run(['openssl', 'pkey', '-pubin', '-in', k['pem'], '-outform', 'DER'], stdin=subprocess.DEVNULL, capture_output=True, timeout=20)
        if der.returncode != 0 or hashlib.sha256(der.stdout).hexdigest() != fp: return False, 'Schlüsseldatei passt nicht zum Fingerabdruck.'
    except Exception: return False, 'Passkey-Schlüssel nicht lesbar.'
    if not upd_key_type_ok(k['alg'], der.stdout): return False, 'Schlüssel-Typ passt nicht zum Algorithmus.'
    ok, why = upd_client_data(cdj, 'webauthn.get', b64u_dec(pend['challenge'], 100) or b'', 'https://' + host)
    if not ok: return False, why
    if len(ad) < 37: return False, 'authenticatorData zu kurz.'   # §6.1
    if not hmac.compare_digest(ad[:32], hashlib.sha256(host.encode()).digest()): return False, 'Falsche Webseite (rpId).'
    fl = ad[32]
    if not fl & 0x01: return False, 'Passkey nicht bestätigt (Anwesenheit fehlt).'
    if not fl & 0x04: return False, 'Ohne Nutzerprüfung (PIN/Fingerabdruck/Gesicht) keine Update-Freigabe.'
    if fl & 0x40 or (not fl & 0x80 and len(ad) != 37): return False, 'authenticatorData unerwartet (Schlüsseldaten/Länge).'
    cnt = struct.unpack('>I', ad[33:37])[0]; old = upd_counts().get(fp, 0)   # §6.1.1
    if (cnt or old) and cnt <= old: return False, 'Zähler des Passkeys springt zurück (%d ≤ %d) – geklonter Schlüssel? Abgelehnt.' % (cnt, old)
    if not upd_sig_ok(k['pem'], k['alg'], ad + hashlib.sha256(cdj).digest(), sig): return False, 'Signatur des Passkeys ungültig.'
    approvals_mark(['upd:' + pend['rid'], 'job:' + pend['job']], int(pend['exp']), now)   # vor dem Ausführen: auch nach einem Absturz nie zweimal
    if cnt: upd_counts_set(fp, cnt)
    return True, 'Passkey-Freigabe %s… (Anfrage %s, %s %s)' % (fp[:16], pend['rid'], pend['teil'], pend['sha'][:12])
def upd_pin_names(teil):
    # Webseite: Checkout der Webseite und (eigener) Checkout des Installers – beide aus demselben Repo; Mastodon: Fork-Quelle
    return ['webseite', 'installer'] if teil == 'webseite' else ['mastodon']
def upd_pins_write(teil, sha, arid, now=None):
    # Einmal-Pins für den freigegebenen Commit (nur root, 0600) → Liste der Pfade; Fehler → OSError
    now = int(time.time() if now is None else now)
    if not upd_rdir(UPD_PIN_DIR): raise OSError('Pin-Ordner %s ist nicht sicher (nur root, 0700).' % UPD_PIN_DIR)
    out = []
    for n in upd_pin_names(teil):
        f = UPD_PIN_DIR + '/' + n
        upd_wfile(f, 'sha=%s\nexp=%d\nrid=%s\n' % (sha, now + UPD_PIN_TTL, arid)); out.append(f)
    return out
def upd_pins_clear(paths):
    for f in paths:
        try: os.unlink(f)
        except OSError: pass
def upd_cmd(teil):
    return (['bash', ROOT_SCRIPT, 'update', '--yes'], 1800) if teil == 'webseite' else (['bash', ROOT_SCRIPT, 'mastodon', 'forkupdate'], 7200)
def upd_answers(gid, now=None):
    # offene Angebote: abgelaufen → weg; Antwort da → einmal prüfen (Erfolg: Pin + Update, sonst abgelehnt) – das Angebot gilt nur einmal
    now = time.time() if now is None else now
    if not os.path.isdir(UPD_PENDING): return 0
    n = 0
    for f in glob.glob(UPD_ANSWERS + '/a-*.json'):   # Antworten ohne offenes Angebot (verbraucht, abgelaufen, erfunden) → weg
        if not os.path.lexists(UPD_PENDING + '/' + os.path.basename(f)[2:]):
            try: os.unlink(f)
            except OSError: pass
    for f in sorted(glob.glob(UPD_PENDING + '/*.json')):
        arid = os.path.basename(f)[:-5]
        if not re.fullmatch(r'[0-9a-f]{16}', arid): continue
        pend = upd_rjson(f)
        if not pend or pend.get('rid') != arid or not re.fullmatch(r'[0-9a-f]{16}', str(pend.get('job', ''))):
            upd_cleanup(arid); continue
        job, arg, by = pend['job'], '%s %s' % (pend['teil'], pend['sha']), str(pend.get('by', ''))
        af = UPD_ANSWERS + '/a-' + arid + '.json'
        if not os.path.lexists(af):
            if now > int(pend['exp']) + APPROVAL_GRACE: upd_cleanup(arid); upd_reject(job, arid, arg, by, 'Abgelaufen – keine Bestätigung mit dem Update-Passkey.', gid); n += 1
            continue
        ans = upd_take(af)
        upd_cleanup(arid)   # einmal: auch eine falsche Antwort verbraucht das Angebot
        n += 1
        b, why = upd_blocked()   # Not-Aus/Sperre zuerst – dann wird nichts geprüft und nichts verbraucht
        ok = not b
        if ok: ok, why = upd_assert_check(pend, ans, now)
        if ok:
            rs_ok, rs_why = root_script_ok()
            if not rs_ok: ok, why = False, 'Root-Script: ' + rs_why
        if not ok: upd_reject(job, arid, arg, by, why, gid); continue
        log('Freigabe ok update_commit von %s: %s' % (by, why))
        try: pins = upd_pins_write(pend['teil'], pend['sha'], arid)
        except OSError as e: upd_reject(job, arid, arg, by, 'Freigabe-Pin nicht geschrieben (%s).' % e, gid, 'Fehler'); continue
        cmd, t = upd_cmd(pend['teil'])
        d = {'id': job, 'action': 'update_commit', 'arg': arg, 'by': by, 'started': int(time.time()), 'state': 'läuft', 'approval': why[:200], 'rid': arid}
        if pend.get('via') == 'claude': d['via'] = 'claude'
        upd_result(job, d, gid); log('ausgeführt update_commit von %s' % by)
        os.environ['GN_LOCK_WAIT'] = str(max(30, t // 2))
        try: rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-update-commit'] + cmd, t)
        finally: os.environ.pop('GN_LOCK_WAIT', None); upd_pins_clear(pins)
        log('fertig update_commit rc=%s' % rc)
        o = SECRET_MASK.sub(r'\1\2\3\4•••', re.sub(r'\x1b\[[0-9;]*m', '', o))
        d.update({'finished': int(time.time()), 'rc': rc, 'state': 'ok' if rc == 0 else 'Fehler', 'out': '\n'.join(o.splitlines()[-60:])}); upd_result(job, d, gid)
    return n
# ---- Registrierung eines Update-Passkeys (nur über „ghostnode freigabe passkey neu“ im Terminal)
def upd_cbor(d, off=0, depth=0):
    # RFC 8949, nur was WebAuthn braucht: ganze Zahlen, Bytes, Text, Listen, Maps, true/false/null; keine unbestimmten Längen, keine Tags → (Wert, neuer Offset)
    if depth > 8 or off >= len(d): raise ValueError('CBOR')
    ib = d[off]; mt, ai = ib >> 5, ib & 31; off += 1
    if ai < 24: n = ai
    elif ai in (24, 25, 26, 27):
        ln = 1 << (ai - 24)
        if off + ln > len(d): raise ValueError('CBOR')
        n = int.from_bytes(d[off:off + ln], 'big'); off += ln
    else: raise ValueError('CBOR')
    if mt == 0: return n, off
    if mt == 1: return -1 - n, off
    if mt in (2, 3):
        if n > 16384 or off + n > len(d): raise ValueError('CBOR')
        b = d[off:off + n]; return (b if mt == 2 else b.decode('utf-8')), off + n
    if mt == 4:
        if n > 64: raise ValueError('CBOR')
        out = []
        for _ in range(n): v, off = upd_cbor(d, off, depth + 1); out.append(v)
        return out, off
    if mt == 5:
        if n > 64: raise ValueError('CBOR')
        out = {}
        for _ in range(n):
            k, off = upd_cbor(d, off, depth + 1)
            if type(k) is not int and type(k) is not str or k in out: raise ValueError('CBOR')   # nie bool (Unterklasse von int)
            out[k], off = upd_cbor(d, off, depth + 1)
        return out, off
    if mt == 7 and ai in (20, 21, 22): return {20: False, 21: True, 22: None}[ai], off
    raise ValueError('CBOR')
def upd_der(tag, c):
    n = len(c)
    ln = bytes([n]) if n < 0x80 else (lambda b: bytes([0x80 | len(b)]) + b)(n.to_bytes((n.bit_length() + 7) // 8, 'big'))
    return bytes([tag]) + ln + c
def upd_der_uint(b):
    b = b.lstrip(b'\0') or b'\0'
    return upd_der(0x02, (b'\0' + b) if b[0] & 0x80 else b)
def upd_cose_der(k):
    # COSE-Schlüssel → (alg, SPKI-DER) oder ValueError (RFC 9053 / RFC 8230 / RFC 5480 / RFC 8410)
    alg, kty = k.get(3), k.get(1)
    if alg == -7:
        x, y = k.get(-2), k.get(-3)
        if kty != 2 or k.get(-1) != 1 or not isinstance(x, bytes) or not isinstance(y, bytes) or len(x) != 32 or len(y) != 32: raise ValueError('ES256-Schlüssel ungültig')
        return alg, UPD_DER_P256 + b'\x04' + x + y
    if alg == -8:
        x = k.get(-2)
        if kty != 1 or k.get(-1) != 6 or not isinstance(x, bytes) or len(x) != 32: raise ValueError('Ed25519-Schlüssel ungültig')
        return alg, UPD_DER_ED25519 + x
    if alg == -257:
        n, e = k.get(-1), k.get(-2)
        if kty != 3 or not isinstance(n, bytes) or not isinstance(e, bytes) or not (256 <= len(n.lstrip(b'\0')) <= 512) or not (1 <= len(e.lstrip(b'\0')) <= 8): raise ValueError('RSA-Schlüssel ungültig')
        ev = int.from_bytes(e, 'big')
        if ev < 3 or not ev % 2: raise ValueError('RSA-Exponent ungültig (ungerade, mindestens 3)')
        rsa = upd_der(0x30, upd_der_uint(n) + upd_der_uint(e))
        return alg, upd_der(0x30, upd_der(0x30, UPD_OID_RSA + b'\x05\x00') + upd_der(0x03, b'\0' + rsa))
    raise ValueError('Algorithmus nicht unterstützt (nur ES256, EdDSA, RS256)')
def upd_pem(der):
    b = base64.b64encode(der).decode()
    return '-----BEGIN PUBLIC KEY-----\n' + '\n'.join(b[i:i + 64] for i in range(0, len(b), 64)) + '\n-----END PUBLIC KEY-----\n'
def upk_reg_new(now=None, domain=None):
    # Einmal-Registrierung: Nonce + Benutzerkennung, 15 Minuten; root-Datei + statische Datei für die Freigabe-Seite → dict
    now = int(time.time() if now is None else now)
    domain = upd_domain() if domain is None else domain
    if not domain: raise OSError('DOMAIN fehlt in /etc/ghostnode/setup.conf')
    if not os.path.isfile(UPD_WEB + '/index.html'): raise OSError('Freigabe-Seite %s fehlt – zuerst: ghostnode update (DNS für %s nötig)' % (UPD_WEB, upd_host(domain)))
    if not upd_rdir(UPD_REG) or not upd_rdir(UPD_WEB + '/r', 0o711): raise OSError('Ordner nicht sicher')
    rid = os.urandom(8).hex(); nonce = os.urandom(32); exp = now + UPD_REG_TTL; host = upd_host(domain)
    st, keys = upd_passkeys()
    upd_wfile(UPD_REG + '/' + rid + '.json', json.dumps({'id': rid, 'challenge': b64u(nonce), 'exp': exp, 'rp': host}))
    page = {'v': 1, 'art': 'registrierung', 'id': rid, 'rp': host, 'rpName': 'GhostNode Update-Freigabe', 'challenge': b64u(nonce), 'exp': exp,
            'user': {'id': b64u(os.urandom(16)), 'name': 'update-freigabe', 'displayName': 'GhostNode Update-Freigabe'},
            'exclude': [b64u(v['cred']) for v in keys.values()] if st == 'an' else [], 'post': 'https://%s/freigabe-ablage.php' % domain}
    upd_wfile(UPD_WEB + '/r/' + rid + '.json', json.dumps(page, ensure_ascii=False), 0o644)
    return {'id': rid, 'url': 'https://%s/#r=%s' % (host, rid), 'exp': exp}
def upk_reg_check(rid, now=None, domain=None):
    # Antwort der Freigabe-Seite zu einer Registrierung prüfen (§7.1) – die Registrierung gilt genau einmal → dict {ok, why | fp, alg, cred, pem, count, rp}
    now = time.time() if now is None else now
    domain = upd_domain() if domain is None else domain
    if not re.fullmatch(r'[0-9a-f]{16}', rid or ''): return {'ok': False, 'why': 'Ungültige Kennung.'}
    reg = upd_rjson(UPD_REG + '/' + rid + '.json')
    ans = upd_take(UPD_ANSWERS + '/r-' + rid + '.json', 32768) if reg else None
    for f in (UPD_REG + '/' + rid + '.json', UPD_WEB + '/r/' + rid + '.json', UPD_ANSWERS + '/r-' + rid + '.json'):
        try: os.unlink(f)
        except OSError: pass
    if not reg: return {'ok': False, 'why': 'Registrierung unbekannt oder schon benutzt – neu starten: ghostnode freigabe passkey neu'}
    if now > int(reg.get('exp', 0)): return {'ok': False, 'why': 'Registrierung abgelaufen – neu starten: ghostnode freigabe passkey neu'}
    host = upd_host(domain)
    if not host or reg.get('rp') != host: return {'ok': False, 'why': 'Domain passt nicht zur Registrierung.'}
    if not isinstance(ans, dict): return {'ok': False, 'why': 'Keine Antwort der Freigabe-Seite.'}
    cid, cdj, att = b64u_dec(ans.get('id'), 1400), b64u_dec(ans.get('cdj'), 11000), b64u_dec(ans.get('att'), 24000)
    if not cid or not cdj or not att: return {'ok': False, 'why': 'Antwort ungültig (Form).'}
    ok, why = upd_client_data(cdj, 'webauthn.create', b64u_dec(reg.get('challenge'), 100) or b'', 'https://' + host)
    if not ok: return {'ok': False, 'why': why}
    try:
        ao, end = upd_cbor(att)
        if end != len(att) or not isinstance(ao, dict) or not isinstance(ao.get('authData'), bytes): raise ValueError('attestationObject')
        ad = ao['authData']
        if len(ad) < 55: raise ValueError('authData zu kurz')
        if not hmac.compare_digest(ad[:32], hashlib.sha256(host.encode()).digest()): return {'ok': False, 'why': 'Falsche Webseite (rpId).'}
        fl = ad[32]
        if not fl & 0x01 or not fl & 0x04: return {'ok': False, 'why': 'Ohne Anwesenheit + Nutzerprüfung (PIN/Fingerabdruck/Gesicht) kein Update-Passkey.'}
        if not fl & 0x40: return {'ok': False, 'why': 'Keine Schlüsseldaten in der Antwort.'}
        cnt = struct.unpack('>I', ad[33:37])[0]; cl = struct.unpack('>H', ad[53:55])[0]
        if cl < 1 or cl > 1023 or 55 + cl > len(ad): raise ValueError('Schlüssel-ID')
        cred = ad[55:55 + cl]
        if not hmac.compare_digest(cred, cid): return {'ok': False, 'why': 'Schlüssel-ID passt nicht zur Antwort.'}
        cose, end2 = upd_cbor(ad, 55 + cl)
        if not isinstance(cose, dict): raise ValueError('COSE')
        if end2 != len(ad) and not fl & 0x80: raise ValueError('überzählige Daten')
        alg, der = upd_cose_der(cose)
    except (ValueError, struct.error, UnicodeDecodeError) as e: return {'ok': False, 'why': 'Antwort nicht lesbar (%s).' % e}
    be, bs = bool(fl & 0x08), bool(fl & 0x10)   # L-F: BE = synchronisierbar (Passkey liegt bei einem Cloud-Anbieter), BS = gerade gesichert
    if bs and not be: return {'ok': False, 'why': 'Flags widersprechen sich (BS ohne BE).'}
    return {'ok': True, 'fp': hashlib.sha256(der).hexdigest(), 'alg': alg, 'typ': UPD_ALGS[alg], 'cred': b64u(cred), 'pem': upd_pem(der), 'count': cnt, 'rp': host, 'be': be, 'bs': bs}
# ---- Stand für die Zentrale
def upd_tick(now=None, fetch=True):
    # alle UPD_EVERY Sekunden: Stand für die Karte „⬆️ Update freigeben“ (status.json → update_info), feste Zweige
    now = time.time() if now is None else now
    try:
        if now - os.path.getmtime(UPD_MARK) < UPD_EVERY: return False
    except FileNotFoundError: pass
    open(UPD_MARK, 'w').close(); os.utime(UPD_MARK, (now, now))
    info = {'checked': int(now), 'teile': {}}
    w = upd_repo_info(upd_dir('webseite'), UPD_BRANCH['webseite'], fetch, teil='webseite')
    if w: info['teile']['webseite'] = w
    try: m = json.load(open(S + '/mastodon.json'))
    except Exception: m = {}
    if isinstance(m, dict) and m.get('installed') and m.get('source') == 'ghostnode':
        mi = upd_repo_info(UPD_MSTDN_SRC, UPD_BRANCH['mastodon'], fetch, teil='mastodon')
        if mi: info['teile']['mastodon'] = mi
    upd_wfile(UPD_INFO, json.dumps(info))
    return True
def upd_info():
    # → {'passkeys', 'host', 'seite', 'sperre', 'teile', 'checked'} für status.json (nur bekannte Felder; keine Schlüssel)
    st, k = upd_passkeys()
    out = {'passkeys': {'state': st, 'count': len(k) if st == 'an' else 0, 'fps': sorted(k) if st == 'an' else [], 'error': k if st == 'fehler' else ''},
           'host': upd_host(), 'seite': os.path.isfile(UPD_WEB + '/index.html'), 'sperre': os.path.lexists(UPD_LOCK), 'teile': {}, 'checked': 0}
    j = upd_rjson(UPD_INFO, 262144)
    if not j: return out
    out['checked'] = j['checked'] if isinstance(j.get('checked'), int) and not isinstance(j.get('checked'), bool) else 0
    for t in ('webseite', 'mastodon'):
        v = (j.get('teile') or {}).get(t) if isinstance(j.get('teile'), dict) else None
        if isinstance(v, dict): out['teile'][t] = v
    return out
def upk_reg_drop(rid):
    # Registrierung verwerfen (Abbruch mit Strg+C im Terminal)
    if not re.fullmatch(r'[0-9a-f]{16}', rid or ''): return False
    for f in (UPD_REG + '/' + rid + '.json', UPD_WEB + '/r/' + rid + '.json', UPD_ANSWERS + '/r-' + rid + '.json'):
        try: os.unlink(f)
        except OSError: pass
    return True
def upd_sweep(now=None):
    # abgelaufene Registrierungen und verwaiste Angebote/Registrierungen der Freigabe-Seite wegräumen (jede Minute)
    now = time.time() if now is None else now
    for f in glob.glob(UPD_REG + '/*.json'):
        r = upd_rjson(f); rid = os.path.basename(f)[:-5]
        if not r or now > int(r.get('exp', 0)) + 60: upk_reg_drop(rid)
    for f in glob.glob(UPD_WEB + '/r/*.json'):
        if not os.path.lexists(UPD_REG + '/' + os.path.basename(f)): upk_reg_drop(os.path.basename(f)[:-5])
    for f in glob.glob(UPD_WEB + '/a/*.json'):
        if not os.path.lexists(UPD_PENDING + '/' + os.path.basename(f)):
            try: os.unlink(f)
            except OSError: pass
    for f in glob.glob(UPD_ANSWERS + '/r-*.json'):
        if not os.path.lexists(UPD_REG + '/' + os.path.basename(f)[2:]):
            try: os.unlink(f)
            except OSError: pass
def upk_cli(argv):
    # Terminal (gn-freigabe): --upk-reg-neu | --upk-reg-pruefen ID | --upk-reg-abbrechen ID → JSON auf stdout
    try:
        if len(argv) == 2 and argv[0] == '--upk-reg-abbrechen': print(json.dumps({'ok': upk_reg_drop(argv[1])})); return 0
        if argv[:1] == ['--upk-reg-neu']: print(json.dumps(upk_reg_new())); return 0
        if len(argv) == 2 and argv[0] == '--upk-reg-pruefen': r = upk_reg_check(argv[1]); print(json.dumps(r)); return 0 if r.get('ok') else 1
    except OSError as e: print(json.dumps({'ok': False, 'why': str(e)})); return 1
    return 2
# <<< gn-update-agent
def job_allowed(act, arg, by, otp, appr, rid):
    # → (True|False, Grund, Hinweis zur Freigabe). Entscheidet für jeden Auftrag, wer ihn geben darf (siehe oben).
    ok, why = superuser_ok(by)   # RootAdmin (ghostnode rootadmin @name): ohne Server-Code (Besitzerin, 2026-12-05)
    if ok:
        if su_only(act, arg) and approvers()[0] != 'aus':   # 🔐 kritisch + Freigabe-Geräte eingetragen → Bestätigung auf dem Gerät
            ok, why = approval_check(appr, rid, act, arg, by)
            return ok, why, (why if ok else '')
        if act == 'nc_tool' and appr is not None and approvers()[0] != 'aus':   # ☁️ Konto-Werkzeug mit Freigabe: Gerät bestätigt → RootAdmin-Merkmal (N1)
            ok, why = approval_check(appr, rid, act, arg, by)
            return ok, why, (why if ok else '')
        return True, '', ''
    if act == 'matrix_bruecke': return False, 'GhostChat-Brücken steuern nur RootAdmins und die eingetragene Besitzerin – nie mit Server-Code oder Freigabe.', ''   # 🔗 gn-matrixbruecke-agent
    if act == 'regeln' and arg not in ('mastodon', 'pixelfed', 'matrix sfw'): return False, '🔞-Regeln verteilen nur RootAdmins und die eingetragene Besitzerin – nie mit Server-Code oder Freigabe.', ''   # 📜 gn-regeln-agent
    if act == 'dienst': return False, 'Dienste-Aufträge geben nur RootAdmins und die eingetragene Besitzerin (ghostnode rootadmin besitzerin NAME) – nie mit Server-Code oder Freigabe.', ''   # 🧩 gn-dienste-agent
    if act == 'ghostsky': return False, 'GhostSky-Aufträge geben nur RootAdmins und die eingetragene Besitzerin (ghostnode rootadmin besitzerin NAME) – nie mit Server-Code oder Freigabe.', ''   # gn-ghostsky-agent
    if appr is not None:   # 🔐 normaler Admin mit Freigabe: statt Server-Code, nie RootAdmin-Aufträge
        if su_only(act, arg): return False, 'Das dürfen nur RootAdmins – auch mit Freigabe nicht.', ''
        ok, why = approval_check(appr, rid, act, arg, by)
        return ok, why, (why if ok else '')
    ok, why = admin_ok(act, arg, otp)   # alle anderen: nie SUPERUSER_ONLY, sonst nur mit eingerichtetem + gültigem Server-Code
    return ok, why, ''
LOG = '/var/log/ghostnode-agent.log'
def otp_code(secret, step):
    h = hmac.new(secret, struct.pack('>Q', step), hashlib.sha1).digest(); o = h[19] & 15
    return '%06d' % ((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000)
def otp_check(code):
    # → (True|False, Grund). Schlüssel muss root gehören und darf für niemanden sonst lesbar sein; jeder Code nur einmal.
    try: st = os.stat(OTP_KEY)
    except FileNotFoundError: return True, ''   # ohne Schlüssel keine Prüfung – admin_ok() lässt Nicht-RootAdmin ohne Schlüssel gar nicht erst zu
    if st.st_uid != 0 or st.st_mode & 0o077: return False, 'Schlüssel für den Server-Code hat falsche Rechte (nur root, 0600).'
    ok, why = path_trusted(OTP_KEY)   # S2: auch Ordner und Link-Ziel
    if not ok: return False, 'Schlüssel für den Server-Code: ' + why
    if not re.fullmatch(r'[0-9]{6}', code or ''): return False, 'Server-Code fehlt.'
    try:
        raw = open(OTP_KEY).read().strip().upper().replace(' ', '')
        secret = base64.b32decode(raw + '=' * (-len(raw) % 8))
    except Exception: return False, 'Schlüssel für den Server-Code ist kaputt – „ghostnode agent-2fa reset“.'
    now = int(time.time()) // 30
    try: last = int(open(OTP_LAST).read().strip() or 0)
    except Exception: last = 0
    for step in range(now - 6, now + 2):   # Agent läuft jede Minute → bis zu 3 Minuten alter Code zählt, aber nur einmal
        if step > last and hmac.compare_digest(otp_code(secret, step), code):
            fd = os.open(OTP_LAST + '.tmp', os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600); os.write(fd, str(step).encode()); os.close(fd); os.replace(OTP_LAST + '.tmp', OTP_LAST)
            return True, ''
    return False, 'Server-Code falsch oder schon benutzt.'
def log(line):
    try:
        fd = os.open(LOG, os.O_WRONLY | os.O_CREAT | os.O_APPEND, 0o600); os.write(fd, (time.strftime('%F %T ') + line + '\n').encode('utf-8', 'replace')); os.close(fd)
    except Exception: pass
SERVICES = ['nginx', 'apache2', 'php-fpm', 'mariadb', 'ghostnode-live', 'ghostnode-bot', 'ghostnode-hr', 'coturn', 'mumble-server', 'ghostnode-mumble-auth', 'vsftpd', 'cron', 'fail2ban', 'pelican-queue', 'pelican-wings', 'ghostnode-mastodon', 'ghostnode-docs', 'postfix', 'rspamd', 'ghostnode-nextcloud']
# ⬆️ „ghostnode update <dienst>“ (Besitzerin 2026-12-18, #86): NUR diese festen Namen (Erlaubt-Liste, nie freie Eingabe, nie an eine Shell) – gleiche Liste wie
# UPD_DIENSTE in server/module/73-update.sh (Test: tools/tests/server_root_test.sh vergleicht beide). Kein apt: Systempakete bleiben bei „apt_upgrade“.
UPD_DIENSTE = ('webseite', 'bot', 'lavalink', 'nexus-live', 'hyperate', 'mumble', 'pma', 'mastodon', 'pixelfed', 'darkroom', 'matrix', 'nextcloud', 'cryptpad', 'mailcow', 'pelican', 'wings', 'nitter', 'socialapi', 'mcp', 'instagram', 'fdroid', 'sylvan', 'dns', 'zweitdomain', 'webmail', 'postfach', 'freigabe', 'upload', 'videocheck', 'gamehub', 'push', 'sky', 'labels', 'code', 'ghostlive', 'translate', 'tts')
ACTIONS = {'backup': ([ '/usr/local/sbin/ghostnode-backup'], 18000),   # 5 h: Mailcow mit Postfächern darf bis 4 h (MCOW_BACKUP_TIMEOUT), dazu Cloud-Ziele
           'update': (['bash', ROOT_SCRIPT, 'update', '--yes'], 1800),
           'update_dienste': (['bash', ROOT_SCRIPT, 'update', 'dienste', '--yes'], 3600),   # alle Dienste, ohne apt (Systempakete: apt_upgrade)
           'check': (['bash', ROOT_SCRIPT, 'check'], 300), 'certs': (['bash', ROOT_SCRIPT, 'certs', '--yes'], 600),
           'watchdog': (['/usr/local/sbin/ghostnode-watchdog'], 120),
           'backup_verify': (['bash', ROOT_SCRIPT, 'backup', 'pruefen'], 900),   # 💾 neuestes Archiv prüfen (nie entschlüsseln)
           'pixelfed_update': (['bash', ROOT_SCRIPT, 'pixelfed', 'update', '--yes'], 3600),   # 📸 festen Pixelfed-Stand einspielen (Backup, Sicherungspunkt, Rücknahme)
           'pixelfed_backup': (['bash', ROOT_SCRIPT, 'pixelfed', 'backup'], 3600),   # 📸 nur Pixelfed sichern (Datenbank + Medien + .env)
           'matrix_update': (['bash', ROOT_SCRIPT, 'matrix', 'update', '--yes'], 3600),   # 💬 festen GhostChat-Stand einspielen (Backup vorher)
           'matrix_backup': (['bash', ROOT_SCRIPT, 'matrix', 'backup'], 3600)}   # 💬 nur GhostChat sichern (Datenbank + Signaturschlüssel + Medien)
CLOUD_CONF = '/etc/ghostnode/cloud.conf'; CLOUD_STATUS = S + '/cloud.status'; CLOUD_BIN = '/usr/local/bin/rclone'   # bis 9.5 (ein Ziel)
CLOUD_CONF_D = '/etc/ghostnode/cloud.d'; CLOUD_STATUS_D = S + '/cloud.d'                                          # ab 9.6: je Ziel <name>.conf/.status
CLOUD_KEYS_D = '/etc/ghostnode/cloud-keys'                                                                         # eigene SSH-Schlüssel (cloud neu --typ=sftp)
def cloud_target(name, conf, status):
    # ein Ziel: nur Einstellungen ohne Geheimnisse + letztes Ergebnis – rclone.conf wird nie gelesen
    c = {}
    for l in open(conf):
        m = re.match(r"^(CLOUD_[A-Z_]+)='([^']*)'$", l.strip())
        if m: c[m.group(1)] = m.group(2)
    num = lambda v: int(v) if re.fullmatch(r'[0-9]{1,18}', v or '') else None
    last = None
    try:
        st = {}
        for l in open(status):
            k, _, v = l.rstrip('\n').partition('=')
            if k in ('time', 'rc', 'size', 'count', 'ok_time', 'total', 'lock_days'): st[k] = num(v)
            elif k in ('file', 'msg'): st[k] = v[:300]
            elif k == 'client': st[k] = v if v in ('eigen', 'standard') else ''
        if st.get('time'): last = st
    except (FileNotFoundError, UnicodeDecodeError): pass
    typ = c.get('CLOUD_TYPE', '')
    extra = {}
    h, u, pt = c.get('CLOUD_HOST', ''), c.get('CLOUD_USER', ''), c.get('CLOUD_PORT', '')
    if re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9.-]{0,252}(:[0-9]{1,5})?', h): extra['host'] = h
    if re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{0,63}', u): extra['user'] = u
    if re.fullmatch(r'[1-9][0-9]{0,4}', pt): extra['port'] = int(pt)
    try:   # öffentlicher Teil des eigenen SSH-Schlüssels (cloud neu --typ=sftp) – der private Teil wird nie gelesen
        kp = CLOUD_KEYS_D + '/' + name + '.pub'
        if stat.S_ISREG(os.lstat(kp).st_mode):
            k = open(kp).read(600).strip()
            if re.fullmatch(r'ssh-ed25519 [A-Za-z0-9+/]{68} [A-Za-z0-9._@-]{1,80}', k): extra['pubkey'] = k
    except (OSError, UnicodeDecodeError): pass
    lp = status[:-7] + '.list' if status.endswith('.status') else ''
    try:   # letzte „cloud liste NAME“: Zeit|Größe|Name (nur Backup-Namen)
        if lp and stat.S_ISREG(os.lstat(lp).st_mode):
            files = []
            for l in open(lp).read(65536).splitlines()[:200]:
                t, _, rest = l.partition('|'); sz, _, n = rest.partition('|')
                if BACKUP_NAME_RE.fullmatch(n) and n.endswith('.age'):
                    files.append({'name': n, 'size': int(sz) if re.fullmatch(r'[0-9]{1,15}', sz) else 0, 'time': t if re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}', t) else ''})
            extra['listing'] = {'time': int(os.path.getmtime(lp)), 'files': files}
    except (OSError, UnicodeDecodeError): pass
    return dict(extra, **{'name': name, 'enabled': c.get('CLOUD_ENABLED') == '1', 'remote': c.get('CLOUD_REMOTE', '')[:64],
            'type': typ if re.fullmatch(r'[a-z0-9_-]{1,32}', typ) else '', 'dir': c.get('CLOUD_DIR', '')[:200], 'keep': num(c.get('CLOUD_KEEP')),
            'bwlimit': c.get('CLOUD_BWLIMIT', '')[:40], 'lock_days': num(c.get('CLOUD_LOCK_DAYS')) or 0, 'last': last,
            'ok_time': (last or {}).get('ok_time') or None, 'count': (last or {}).get('count'), 'total': (last or {}).get('total'),
            'client': (last or {}).get('client') or ''})
SPEICHER_JSON = S + '/speicher.json'   # schreibt „ghostnode speicher …“ (Wächter alle 5 min) – nur root
def speicher_info():
    # 🗄 Zusatzspeicher: nur bekannte Felder in geprüfter Form (Host/Benutzer zur Anzeige, nie Schlüssel)
    try: j = json.load(open(SPEICHER_JSON, encoding='utf-8', errors='replace'))
    except Exception: return None
    if not isinstance(j, dict): return None
    if not j.get('configured'): return {'configured': False}
    num = lambda v: v if isinstance(v, int) and not isinstance(v, bool) and 0 <= v < 10**18 else None
    txt = lambda v, rx: v if isinstance(v, str) and re.fullmatch(rx, v) else ''
    out = {'configured': True, 'on': j.get('on') is True, 'mounted': j.get('mounted') is True, 'time': num(j.get('time')),
           'host': txt(j.get('host'), r'[A-Za-z0-9.-]{1,253}'), 'user': txt(j.get('user'), r'[A-Za-z0-9._-]{1,64}'), 'port': num(j.get('port')),
           'dir': txt(j.get('dir'), r'[A-Za-z0-9_./-]{1,120}'), 'cache': txt(j.get('cache'), r'writes|full'),
           'total': num(j.get('total')), 'used': num(j.get('used')), 'free': num(j.get('free')), 'warn_pct': num(j.get('warn_pct')) or 90, 'bereiche': []}
    for b in (j.get('bereiche') or [])[:20]:
        if not isinstance(b, dict) or not re.fullmatch(r'[a-z][a-z0-9-]{1,30}', str(b.get('name', ''))): continue
        out['bereiche'].append({'name': b['name'], 'label': str(b.get('label', ''))[:120], 'path': txt(b.get('path'), r'/[A-Za-z0-9._/-]{1,250}'),
                                'installed': b.get('installed') is True, 'active': b.get('active') is True, 'mounted': b.get('mounted') is True,
                                'size': num(b.get('size')), 'since': num(b.get('since'))})
    jb = j.get('job') if isinstance(j.get('job'), dict) else {}
    pct = num(jb.get('pct'))
    out['job'] = {'time': num(jb.get('time')), 'state': txt(jb.get('state'), r'läuft|ok|Fehler'), 'msg': str(jb.get('msg', ''))[:200],
                  # Fortschritt eines laufenden Umzugs (rclone --stats-one-line): Phase, Prozent, übertragen/gesamt, Tempo, Restzeit
                  'phase': txt(jb.get('phase'), r'messen|probe|vorab|pruefen|abgleich|umschalten'), 'pct': pct if pct is not None and pct <= 100 else None,
                  'done': txt(jb.get('done'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}'), 'total': txt(jb.get('total'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}'),
                  'speed': txt(jb.get('speed'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}/s'), 'eta': txt(jb.get('eta'), r'[0-9a-z.-]{1,20}')}
    return out
SPI_JSON = S + '/speicher-import.json'   # schreibt „ghostnode speicher import …“ – nur root, ohne Token/Passwort
def speicher_import_info():
    # 📥 Umzug aus einer Cloud auf die Storage Box: nur bekannte Felder in geprüfter Form (nie Token, nie rclone.conf)
    try: j = json.load(open(SPI_JSON, encoding='utf-8', errors='replace'))
    except Exception: return None
    if not isinstance(j, dict): return None
    if not j.get('configured'): return {'configured': False}
    num = lambda v: v if isinstance(v, int) and not isinstance(v, bool) and 0 <= v < 10**18 else None
    txt = lambda v, rx: v if isinstance(v, str) and re.fullmatch(rx, v) else ''
    jb = j.get('job') if isinstance(j.get('job'), dict) else {}
    ck = j.get('check') if isinstance(j.get('check'), dict) else {}
    pct = num(jb.get('pct'))
    return {'configured': True, 'time': num(j.get('time')), 'anbieter': txt(j.get('anbieter'), r'onedrive|google|dropbox|pcloud|box|icloud'),
            'us': j.get('us') is True, 'host': txt(j.get('host'), r'[A-Za-z0-9.-]{1,253}'), 'user': txt(j.get('user'), r'[A-Za-z0-9._-]{1,64}'),
            'port': num(j.get('port')), 'ziel': txt(j.get('ziel'), r'[A-Za-z0-9_./-]{1,120}'), 'auth': txt(j.get('auth'), r'passwort|schluessel'),
            'bwlimit': txt(j.get('bwlimit'), r'[0-9.]{1,8}[KMG]?'), 'since': num(j.get('since')), 'ready': j.get('ready') is True,
            'running': j.get('running') is True, 'complete': j.get('complete') is True,
            'safety_warn': txt(j.get('safety_warn'), r'(Not-Aus|Wartung)( und Wartung)?'),
            'job': {'time': num(jb.get('time')), 'state': txt(jb.get('state'), r'läuft|ok|Fehler|gestoppt'), 'msg': str(jb.get('msg', ''))[:200],
                    'phase': txt(jb.get('phase'), r'kopieren|pruefen'), 'pct': pct if pct is not None and pct <= 100 else None,
                    'done': txt(jb.get('done'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}'), 'total': txt(jb.get('total'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}'),
                    'speed': txt(jb.get('speed'), r'[0-9.]{1,12} ?[A-Za-z]{0,6}/s'), 'eta': txt(jb.get('eta'), r'[0-9a-z.-]{1,20}'), 'errors': num(jb.get('errors'))},
            'check': {k: num(ck.get(k)) for k in ('time', 'rc', 'ok', 'missing', 'differ', 'errors', 'src_count', 'src_bytes', 'dst_count', 'dst_bytes')}}
def cloud_info():
    # Cloud-Kopie der Backups (ghostnode cloud …): Liste „targets“ je Ziel; die alten Einzelfelder (erstes Ziel) bleiben für ältere Webseiten
    try: names = [f[:-5] for f in os.listdir(CLOUD_CONF_D) if f.endswith('.conf') and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_-]{0,31}', f[:-5])]
    except FileNotFoundError: names = []
    names.sort(key=lambda n: (not n.isdigit(), int(n) if n.isdigit() else 0, n))
    targets = [cloud_target(n, CLOUD_CONF_D + '/' + n + '.conf', CLOUD_STATUS_D + '/' + n + '.status') for n in names[:20]]
    if not targets and os.path.exists(CLOUD_CONF): targets = [cloud_target('1', CLOUD_CONF, CLOUD_STATUS)]   # noch nicht übernommen
    if not targets: return {'configured': False, 'targets': []}
    out = {'configured': True, 'rclone': os.path.exists(CLOUD_BIN), 'targets': targets}
    for k in ('enabled', 'remote', 'type', 'dir', 'keep', 'bwlimit', 'last', 'ok_time', 'count'): out[k] = targets[0][k]
    return out
# 💾 Backup-Bereich der Webseite: Aufträge je Cloud-Ziel – Name wie cloud_name_ok im Root-Script und nur eingerichtete Ziele
CLOUD_NAME_RE = re.compile(r'[A-Za-z0-9][A-Za-z0-9_-]{0,31}')
def cloud_name_known(name):
    if not CLOUD_NAME_RE.fullmatch(name or ''): return False
    p = CLOUD_CONF_D + '/' + name + '.conf'
    if os.path.isfile(p) and not os.path.islink(p): return True
    return name == '1' and os.path.isfile(CLOUD_CONF) and not os.path.islink(CLOUD_CONF) and not os.path.lexists(p)   # alte cloud.conf (noch nicht übernommen)
# 💾 Zentrale: Ziele anlegen/ändern/entfernen/auflisten – Argumente „NAME [schlüssel=wert …]“, jeder Wert wie im Root-Script geprüft
CLOUD_HOST_RE = re.compile(r'[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?')
def cloud_dir_ok(d):
    return bool(re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}', d)) and '/../' not in '/' + d + '/' and '/./' not in '/' + d + '/' and not d.endswith('/') and '//' not in d
CLOUD_CHECKS = {
    'host': lambda v: bool(CLOUD_HOST_RE.fullmatch(v)) and '..' not in v,
    'user': lambda v: bool(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{0,63}', v)),
    'port': lambda v: bool(re.fullmatch(r'[1-9][0-9]{0,4}', v)) and int(v) <= 65535,
    'dir': cloud_dir_ok,
    'keep': lambda v: bool(re.fullmatch(r'[1-9][0-9]{0,2}', v)) and int(v) <= 365,
    'bw': lambda v: bool(re.fullmatch(r'-|[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?(:[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?)?', v)),
    'lock': lambda v: bool(re.fullmatch(r'0|[1-9][0-9]{0,3}', v)) and int(v) <= 3650,
    'endpoint': lambda v: bool(re.fullmatch(r'[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?::[1-9][0-9]{0,4})?', v)) and '..' not in v,
    'region': lambda v: bool(re.fullmatch(r'-|[a-z0-9][a-z0-9-]{0,39}', v)),
    'an': lambda v: v in ('0', '1'),
}
CLOUD_FLAGS = {'host': '--host=', 'user': '--benutzer=', 'port': '--port=', 'dir': '--dir=', 'keep': '--keep=', 'bw': '--bwlimit=', 'lock': '--lock=',
               'endpoint': '--endpoint=', 'region': '--region=', 'an': '--an='}
def cloud_kv(tokens, allowed):
    out = {}
    for t in tokens:
        k, sep, v = t.partition('=')
        if not sep or k not in allowed or k in out or not CLOUD_CHECKS[k](v): return None
        out[k] = v
    return out
def cloud_flags(o): return [CLOUD_FLAGS[k] + o[k] for k in sorted(o)]
def cloud_name_free(name):
    # neuer Name: gültig, weder Ziel noch Link noch alte cloud.conf („1“)
    if not CLOUD_NAME_RE.fullmatch(name or ''): return False
    if os.path.lexists(CLOUD_CONF_D + '/' + name + '.conf'): return False
    return not (name == '1' and os.path.lexists(CLOUD_CONF))
CRED_RE = re.compile(r'[A-Za-z0-9+/=._~-]{8,128}')   # wie cloud_cred_ok im Root-Script
# S3-Zugangsdaten aus der Zentrale: die Webseite verschlüsselt sie (RSA-OAEP) an den öffentlichen Schlüssel aus status.json;
# entschlüsseln kann nur root (SEAL_KEY 0600). Klartext nur im Speicher und über stdin an „ghostnode cloud neu … --zugang-stdin“.
SEAL_KEY = '/etc/ghostnode/agent-seal.key'
def seal_key_ok():
    try: st = os.lstat(SEAL_KEY)
    except OSError: return False
    return stat.S_ISREG(st.st_mode) and st.st_uid == 0 and not st.st_mode & 0o077 and path_trusted(SEAL_KEY)[0]   # S2: auch der Ordner
def seal_pub():
    if not os.path.lexists(SEAL_KEY):
        tmp = SEAL_KEY + '.tmp'; old = os.umask(0o077)
        try:
            if os.path.lexists(tmp): os.unlink(tmp)
            rc, o = sh(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:4096', '-out', tmp], 300)
        finally: os.umask(old)
        if rc != 0 or not os.path.isfile(tmp): return ''
        os.chmod(tmp, 0o600); os.replace(tmp, SEAL_KEY)
    if not seal_key_ok(): return ''
    rc, o = sh(['openssl', 'pkey', '-in', SEAL_KEY, '-pubout'], 30)
    m = re.search(r'-----BEGIN PUBLIC KEY-----\n[A-Za-z0-9+/=\n]{300,1200}-----END PUBLIC KEY-----', o)
    return m.group(0) + '\n' if rc == 0 and m else ''
def seal_open(b64, rid, name):
    # → „ID\nGEHEIMNIS\n“ oder None. Gebunden an diesen Auftrag (id, Ziel, Zeit) – ein kopierter Umschlag nützt für nichts anderes.
    if not isinstance(b64, str) or not re.fullmatch(r'[A-Za-z0-9+/]{300,1400}={0,2}', b64) or not seal_key_ok(): return None
    try:
        ct = base64.b64decode(b64, validate=True)
        r = subprocess.run(['openssl', 'pkeyutl', '-decrypt', '-inkey', SEAL_KEY, '-pkeyopt', 'rsa_padding_mode:oaep'], input=ct, capture_output=True, timeout=30)
        if r.returncode != 0: return None
        d = json.loads(r.stdout.decode('utf-8'))
    except Exception: return None
    if not isinstance(d, dict) or d.get('rid') != rid or d.get('n') != name: return None
    try:
        if abs(time.time() - float(d.get('ts', 0))) > 900: return None
    except Exception: return None
    k, sec = str(d.get('k', '')), str(d.get('s', ''))
    if not CRED_RE.fullmatch(k) or not CRED_RE.fullmatch(sec): return None
    return k + '\n' + sec + '\n'
BACKUP_DIR = '/var/backups/ghostnode'; BACKUP_HOOKS_D = '/etc/ghostnode/backup.d'; BACKUP_RECIPIENTS = '/etc/ghostnode/backup-recipients.txt'
BACKUP_KEEP_DAYS = 14; BACKUP_SCHEDULE = '17 3 * * *'   # Standard wie ghostnode-backup und /etc/cron.d/ghostnode (ohne backup.conf)
BACKUP_CONF = '/etc/ghostnode/backup.conf'; BACKUP_VERIFY = S + '/backup-verify.status'   # „ghostnode backup einstellen|pruefen“
BACKUP_RUN = S + '/backup-lauf.status'   # Laufstand von ghostnode-backup
BACKUP_RESTORETEST = S + '/backup-restoretest.status'   # „ghostnode backup test“: Monatslauf
BACKUP_RESTORETEST_HAND = S + '/backup-restoretest-hand.status'   # … von Hand
def backup_plan():
    # → (Tage, Cron-Zeit) aus backup.conf – gleiche Grenzen wie bk_days_ok/bk_time_ok im Root-Script
    keep, sched = BACKUP_KEEP_DAYS, BACKUP_SCHEDULE
    if os.path.lexists(BACKUP_CONF) and not path_trusted(BACKUP_CONF)[0]: return keep, sched   # S2: unsicher → Vorgaben (wie ghostnode-backup)
    try:
        for l in open(BACKUP_CONF).read(4096).splitlines():
            m = re.fullmatch(r"BACKUP_KEEP_DAYS='([1-9][0-9]{0,2})'", l)
            if m and 3 <= int(m.group(1)) <= 365: keep = int(m.group(1))
            m = re.fullmatch(r"BACKUP_TIME='([01][0-9]|2[0-3]):([0-5][0-9])'", l)
            if m: sched = '%d %d * * *' % (int(m.group(2)), int(m.group(1)))
    except (OSError, UnicodeDecodeError): pass
    return keep, sched
def backup_local_newest():
    # „Archive nur in der Cloud“ (ghostnode backup einstellen --nur-cloud=an): lokal bleibt nur das neueste, ältere nach Cloud-Nachweis
    if not os.path.lexists(BACKUP_CONF) or not path_trusted(BACKUP_CONF)[0]: return False
    on = False
    try:
        for l in open(BACKUP_CONF).read(4096).splitlines():
            m = re.fullmatch(r"BACKUP_LOCAL_NEWEST='([01])'", l)
            if m: on = m.group(1) == '1'
    except (OSError, UnicodeDecodeError): pass
    return on
def backup_recipient_keys():
    # öffentliche Empfänger der Backup-Verschlüsselung (age1… bzw. SSH-Schlüssel) – nicht geheim, gekürzt zur Anzeige
    keys = []
    try:
        for l in open(BACKUP_RECIPIENTS).read(65536).splitlines():
            l = l.strip()
            if re.fullmatch(r'age1[0-9a-z]{58}', l): keys.append(l[:12] + '…' + l[-6:])
            elif re.fullmatch(r'(ssh-ed25519|ssh-rsa) [A-Za-z0-9+/=]{40,800}( .*)?', l): keys.append(l.split()[0] + ' …' + l.split()[1][-8:])
    except (OSError, UnicodeDecodeError): pass
    return keys[:10]
def backup_verify_info(path=None):
    st = {}
    try:
        for l in open(path or BACKUP_VERIFY).read(4096).splitlines():
            k, _, v = l.partition('=')
            if k in ('time', 'rc', 'size') and re.fullmatch(r'[0-9]{1,15}', v): st[k] = int(v)
            elif k == 'file' and BACKUP_NAME_RE.fullmatch(v): st[k] = v
            elif k == 'msg': st[k] = v[:300]
            elif k == 'state' and v in ('laeuft', 'abgebrochen', 'uebersprungen'): st[k] = v
    except (OSError, UnicodeDecodeError): return None
    return st if st.get('time') else None
BACKUP_NAME_RE = re.compile(r'ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?')
def backup_run_info():
    # Laufstand von ghostnode-backup: „laeuft“/„archiv“ gelten nur, solange der Prozess noch lebt – sonst „offen“ (nicht zu Ende gekommen)
    st = {}
    try:
        for l in open(BACKUP_RUN).read(4096).splitlines():
            k, _, v = l.partition('=')
            if k in ('time', 'start', 'rc', 'pid') and re.fullmatch(r'[0-9]{1,15}', v): st[k] = int(v)
            elif k == 'state' and v in ('laeuft', 'archiv', 'fertig', 'abgebrochen'): st[k] = v
            elif k == 'file' and BACKUP_NAME_RE.fullmatch(v): st[k] = v
    except (OSError, UnicodeDecodeError): return None
    if not st.get('time') or 'state' not in st: return None
    pid = st.pop('pid', 0)
    if st['state'] in ('laeuft', 'archiv'):
        try:
            with open('/proc/%d/cmdline' % pid, 'rb') as f: alive = b'ghostnode-backup' in f.read(4096)
        except OSError: alive = False
        st['alive'] = alive
    return st
def backup_info():
    # Server-Backups für die Webseite: nur Name, Größe, Zeit (Archive werden nie geöffnet), Namen der Hooks, ob ein age-Empfänger eingetragen ist
    arch = []
    try: names = os.listdir(BACKUP_DIR)
    except (FileNotFoundError, NotADirectoryError, PermissionError): names = []
    for n in names:
        if not BACKUP_NAME_RE.fullmatch(n): continue
        try: st = os.lstat(os.path.join(BACKUP_DIR, n))
        except OSError: continue
        if not stat.S_ISREG(st.st_mode): continue   # keine Links, keine Ordner
        arch.append({'name': n, 'size': st.st_size, 'time': int(st.st_mtime), 'enc': n.endswith('.age')})
    arch.sort(key=lambda a: (a['time'], a['name']), reverse=True)
    try: hooks = sorted(f[:-3] for f in os.listdir(BACKUP_HOOKS_D) if f.endswith('.sh') and re.fullmatch(r'[a-z0-9_-]{1,40}', f[:-3]))
    except (FileNotFoundError, NotADirectoryError, PermissionError): hooks = []
    try: rcpt = os.path.getsize(BACKUP_RECIPIENTS) > 0
    except OSError: rcpt = False
    keep, sched = backup_plan()
    out = {'dir': BACKUP_DIR, 'keep_days': keep, 'local_newest': backup_local_newest(), 'schedule': sched, 'recipients': rcpt, 'recipient_keys': backup_recipient_keys(), 'hooks': hooks[:20],
           'archives': arch[:30], 'count': len(arch), 'total': sum(a['size'] for a in arch), 'sqlite_copy': True}   # jedes Backup enthält datenbank-sqlite/webseite (Spiegel in die alte MySQL entfällt, 2026-12-08)
    try: du = shutil.disk_usage(BACKUP_DIR); out['disk'] = {'total': du.total, 'free': du.free}
    except OSError: pass
    v = backup_verify_info()
    if v: out['verify'] = v
    run = backup_run_info()
    if run: out['run'] = run
    r = backup_verify_info(BACKUP_RESTORETEST)
    if r: out['restoretest'] = r
    h = backup_verify_info(BACKUP_RESTORETEST_HAND)
    if h: out['restoretest_hand'] = h
    return out
def sh(cmd, t=20, inp=None):
    # inp: nur für Zugangsdaten (über stdin, nie argv) – wird nie protokolliert
    try: r = subprocess.run(cmd, capture_output=True, text=True, timeout=t, input=inp, stdin=None if inp is not None else subprocess.DEVNULL); return r.returncode, (r.stdout + r.stderr)
    except Exception as e: return 1, str(e)
def conf():
    c = {}
    try:
        for l in open('/etc/ghostnode/setup.conf'):
            m = re.match(r"^([A-Z_]+)='(.*)'$", l.strip())
            if m: c[m.group(1)] = m.group(2)
    except Exception: pass
    return c
def fpm():
    u = sorted(os.path.basename(x)[:-8] for x in glob.glob('/lib/systemd/system/php*-fpm.service')) or sorted(os.path.basename(x) for x in glob.glob('/etc/init.d/php*-fpm'))
    own = [x for x in u if os.path.exists('/etc/php/%s/fpm/pool.d/ghostnode.conf' % x[3:-4])]   # die PHP-Version der Webseite (Panel kann eine zweite haben)
    u = own or u
    return u[-1] if u else 'php-fpm'
def unit(n): return fpm() if n == 'php-fpm' else n
def exists(n):
    u = unit(n)
    return any(os.path.exists(p) for p in ('/lib/systemd/system/%s.service' % u, '/etc/systemd/system/%s.service' % u, '/etc/init.d/' + u, '/run/%s.pid' % u))
def active(n):
    u = unit(n)
    if os.path.isdir('/run/systemd/system'): return sh(['systemctl', 'is-active', u], 5)[1].strip() == 'active'
    pidf = '/run/%s.pid' % u
    if os.path.exists(pidf):
        try: os.kill(int(open(pidf).read().strip()), 0); return True
        except Exception: return False
    proc = {'mariadb': 'mariadbd|mysqld', 'coturn': 'turnserver', 'mumble-server': 'murmurd|mumble-server', 'php-fpm': 'php-fpm'}.get(n, n)
    return sh(['pgrep', '-f', proc], 5)[0] == 0
def gitv(d):
    if not os.path.isdir(d + '/.git'): return None
    rc, o = sh(['git', '-c', 'safe.directory=*', '-C', d, 'log', '-1', '--format=%h|%cI|%s'], 10)
    if rc: return None
    h, t, m = (o.strip().split('|', 2) + ['', ''])[:3]
    return {'hash': h, 'date': t, 'msg': m[:120]}
AK = '/root/.ssh/authorized_keys'
KEYRE = re.compile(r'^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) [A-Za-z0-9+/=]{40,1000}( [\x20-\x7e]{0,100})?$')
def keys():
    out = []
    try: lines = open(AK).read().splitlines()
    except Exception: return out
    for l in lines:
        l = l.strip()
        if not l or l.startswith('#'): continue
        tmp = S + '/.k'; open(tmp, 'w').write(l + '\n'); rc, o = sh(['ssh-keygen', '-lf', tmp], 10); os.unlink(tmp)
        p = o.split()
        if rc == 0 and len(p) >= 2: out.append({'bits': p[0], 'fp': p[1], 'comment': ' '.join(p[2:-1])[:80], 'type': p[-1].strip('()')})
    return out
def sshd_opt(name):
    rc, o = sh(['sshd', '-T'], 10)
    for l in o.splitlines():
        k, _, v = l.partition(' ')
        if k == name: return v.strip()
    return ''
def ssh_info():
    unit = 'ssh' if os.path.exists('/lib/systemd/system/ssh.service') else 'sshd'
    info = {'active': active(unit) if exists(unit) else False, 'port': sshd_opt('port'), 'password': sshd_opt('passwordauthentication'),
            'root': sshd_opt('permitrootlogin'), 'keys': keys(), 'logins': [], 'failed_24h': None}
    # 9.6: Debian 13 hat kein „last“ mehr (util-linux) – dann „wtmpdb last“; fehlt beides, bleibt die Liste leer (keine Fehlermeldung)
    import shutil
    lastcmd = ['last', '-n', '12', '-i', '-w'] if shutil.which('last') else (['wtmpdb', 'last', '-n', '12'] if shutil.which('wtmpdb') else None)
    rc, o = sh(lastcmd, 10) if lastcmd else (1, '')
    info['logins'] = [l for l in o.splitlines() if l.strip() and not l.startswith('wtmp')][:12] if rc == 0 else []
    rc, o = sh(['journalctl', '-u', unit, '--since', '-24h', '--no-pager', '-o', 'cat'], 20)
    if rc == 0: info['failed_24h'] = len([l for l in o.splitlines() if 'Failed password' in l or 'Invalid user' in l])
    return info
def f2b_info():
    rc, o = sh(['fail2ban-client', 'status'], 10)
    if rc: return []
    m = re.search(r'Jail list:\s*(.*)', o); out = []
    for j in [x.strip() for x in (m.group(1) if m else '').split(',') if x.strip()]:
        rc, o2 = sh(['fail2ban-client', 'status', j], 10)
        b = re.search(r'Banned IP list:\s*(.*)', o2); t = re.search(r'Total banned:\s*(\d+)', o2)
        out.append({'jail': j, 'banned': (b.group(1).split() if b else [])[:50], 'total': int(t.group(1)) if t else 0})
    return out
def procs_snapshot(top=40):
    # 9.0: Top-Prozesse nach CPU für die Prozessanzeige der Webseite (Rückfall, wenn PHP /proc nicht lesen darf)
    import pwd
    hz = os.sysconf('SC_CLK_TCK'); page = os.sysconf('SC_PAGE_SIZE')
    def cpu():
        out = []
        for l in open('/proc/stat'):
            if not l.startswith('cpu'): continue
            v = [int(x) for x in l.split()[1:9]]; v += [0] * (8 - len(v))
            out.append((sum(v) - v[3] - v[4], sum(v)))
        return out
    def plist():
        r = {}
        for d in os.listdir('/proc'):
            if not d.isdigit(): continue
            try:
                raw = open('/proc/%s/stat' % d).read(); i = raw.rindex(')'); f = raw[i + 2:].split()
                r[int(d)] = (int(f[11]) + int(f[12]), int(f[19]), int(f[17]), int(f[21]), f[0], raw[raw.index('(') + 1:i])
            except Exception: pass
        return r
    c1, p1 = cpu(), plist(); time.sleep(1); c2, p2 = cpu(), plist()
    cores = [round(max(0.0, min(100.0, (b[0] - a[0]) * 100.0 / max(1, b[1] - a[1]))), 1) for a, b in zip(c1[1:], c2[1:])]
    wall = max(1, (c2[0][1] - c1[0][1]) / max(1, len(cores)))
    up = float(open('/proc/uptime').read().split()[0])
    mt = 1
    for l in open('/proc/meminfo'):
        if l.startswith('MemTotal:'): mt = int(l.split()[1]) * 1024
    rows = []; threads = 0; running = 0
    mask = re.compile(r'(--?(?:pass(?:word)?|pwd|token|secret|api[-_]?key|key|auth)(?:=|\s+))\S+', re.I)
    for pid, (ticks, thr, start, rss, st, comm) in p2.items():
        threads += thr; running += st == 'R'
        old = p1.get(pid)
        pc = (ticks - old[0]) * 100.0 / wall if old and old[2] == start else 0.0
        try: uid = os.stat('/proc/%d' % pid).st_uid; user = pwd.getpwuid(uid).pw_name
        except Exception: user = '?'
        try: cmd = open('/proc/%d/cmdline' % pid, 'rb').read().replace(b'\0', b' ').decode('utf-8', 'replace').strip()
        except Exception: cmd = ''
        rows.append({'pid': pid, 'user': user, 'cpu': round(pc, 1), 'mem': round(rss * page * 100.0 / mt, 1), 'rss': rss * page,
                     'time': max(0, int(up - start / hz)), 'state': st, 'threads': thr, 'cmd': mask.sub(r'\1•••', cmd or '[%s]' % comm)[:200]})
    rows.sort(key=lambda r: (r['cpu'], r['rss']), reverse=True)
    return {'time': int(time.time()), 'cores': cores, 'tasks': len(rows), 'threads': threads, 'running': running, 'list': rows[:top]}
def disks(c):   # je Dateisystem einmal: System, Webseite, Datenbank, Backups, Dienste, Spielserver (Warnung ab 80 % im Admin)
    out, seen = [], {}
    for label, p in (('System', '/'), ('Webseite', c.get('WEB_DIR', '/var/www/ghostnode')), ('Datenbank', '/var/lib/mysql'), ('Backups', '/var/backups/ghostnode'),
                     ('Dienste', '/opt/ghostnode'), ('Spielserver', '/var/lib/pelican'), ('Spielserver', '/var/lib/pterodactyl')):
        try:
            if not os.path.exists(p): continue
            dev = os.stat(p).st_dev
            if dev in seen:
                if label not in seen[dev]['labels']: seen[dev]['labels'].append(label)
                continue
            m = os.path.realpath(p)
            while m != '/' and not os.path.ismount(m): m = os.path.dirname(m)
            du = shutil.disk_usage(p)
            seen[dev] = {'mount': m, 'labels': [label], 'total': du.total, 'used': du.used, 'free': du.free}; out.append(seen[dev])
        except Exception: pass
    return out
def kv_on(f, key):
    # „KEY='1'“ in einer Einstellungsdatei des Root-Scripts (save_kv)?
    try: return any(l.strip() == "%s='1'" % key for l in open(f))
    except Exception: return False
def svc_wanted(n):
    # Postfix nur mit eingeschaltetem Postfach, rspamd nur mit Mailserver – sonst wären sie absichtlich aus und würden als Fehler gemeldet
    if n in ('postfix', 'rspamd'):   # 9.6: Mailcow hält die Mail-Ports → der eigene Stack ruht absichtlich
        try:
            if any(l.strip() == "MCOW_STAGE='live'" for l in open('/etc/ghostnode/mailcow.conf')): return False
        except Exception: pass
    if n == 'postfix': return kv_on('/etc/ghostnode/postfach.conf', 'PF_ON')
    if n == 'rspamd': return kv_on('/etc/ghostnode/mail.conf', 'MAIL_ON')
    return True
MAIL_COUNTS = S + '/mail-counts.json'
def mail_counts(now=None, journal=None):
    # 9.7: Zahlen der letzten 24 h aus dem Postfix-Protokoll (nur Summen, keine Adressen) – höchstens alle 5 Minuten neu gezählt
    now = time.time() if now is None else now
    try:
        if now - os.path.getmtime(MAIL_COUNTS) < 300: return json.load(open(MAIL_COUNTS))
    except Exception: pass
    if journal is None:
        rc, journal = sh(['journalctl', '-u', 'postfix@-', '--since', '-24h', '--no-pager', '-o', 'cat'], 60)
        if rc: return None
    c = {'in': 0, 'out': 0, 'rejected': 0, 'bounced': 0}
    for l in journal.splitlines():
        if 'status=sent' in l: c['in' if 'relay=gnpostfach' in l else 'out'] += 1
        elif 'status=bounced' in l: c['bounced'] += 1
        elif 'NOQUEUE: reject' in l or 'milter-reject' in l: c['rejected'] += 1
    try:
        with open(MAIL_COUNTS + '.tmp', 'w') as f: json.dump(c, f)
        os.replace(MAIL_COUNTS + '.tmp', MAIL_COUNTS)
    except Exception: pass
    return c
def mail_queue():
    rc, o = sh(['postqueue', '-j'], 20)
    return len([l for l in o.splitlines() if l.strip().startswith('{')]) if rc == 0 else None
def mail_info():
    m = json.load(open(S + '/mail.json'))
    if not isinstance(m, dict): return None
    keep = {k: m.get(k) for k in ('on', 'domain', 'relay', 'rbl', 'virus', 'tls', 'dkim', 'dkim_selector', 'dns', 'dns_time', 'updated', 'direct_ok')}
    keep['postfix'] = active('postfix') if exists('postfix') else None
    keep['rspamd'] = active('rspamd') if exists('rspamd') else None
    if keep.get('on'): keep['queue'] = mail_queue(); keep['last24'] = mail_counts()
    return keep
def net_stat(now):   # Netz (Admin-App/Uhr): Summe aller Schnittstellen ohne lo/Docker, Bytes und Rate seit der letzten Minute
    rx = tx = 0
    try:
        for l in open('/proc/net/dev').read().splitlines()[2:]:
            n, d = l.split(':', 1); n = n.strip()
            if n == 'lo' or n.startswith(('veth', 'docker', 'br-')): continue
            v = d.split(); rx += int(v[0]); tx += int(v[8])
    except Exception: return None
    out = {'rx': rx, 'tx': tx, 'rx_bps': None, 'tx_bps': None}
    try:
        t0, r0, x0 = [int(x) for x in open(S + '/net.prev').read().split()]
        if 0 < now - t0 <= 600 and rx >= r0 and tx >= x0: out['rx_bps'] = (rx - r0) // (now - t0); out['tx_bps'] = (tx - x0) // (now - t0)
    except Exception: pass
    try: open(S + '/net.prev', 'w').write('%d %d %d' % (now, rx, tx))
    except Exception: pass
    return out
def safety_refresh(c, now):
    # Anmeldebild (ghostnode motd): Not-Aus/Wartung der Webseite als kleine Datei zwischenspeichern – aus DERSELBEN Abfrage wie die Update-Sperre
    # (upd_web_state, ein PHP-Aufruf je Lauf, höchstens alle 4 min). Fehler → Datei bleibt (das Anmeldebild ignoriert Stände älter als 30 min).
    f = S + '/safety.json'
    try:
        if now - os.path.getmtime(f) < 240: return
    except OSError: pass
    st = upd_web_state()
    if not st: return
    tmp = f + '.tmp'
    with open(tmp, 'w') as fh: json.dump({'time': now, 'panik': st['panik'], 'wartung': st['wartung']}, fh)
    os.chmod(tmp, 0o640); os.chown(tmp, 0, grp.getgrnam(APP_GROUP).gr_gid); os.replace(tmp, f)
def status():
    c = conf(); now = int(time.time())
    mem = {}
    for l in open('/proc/meminfo'):
        k, v = l.split(':', 1); mem[k] = int(v.split()[0]) * 1024
    du = shutil.disk_usage('/')
    out = {'time': now, 'host': socket.gethostname(), 'domain': c.get('DOMAIN', ''), 'role': c.get('ROLE', ''),
           'os': next((l.split('=', 1)[1].strip().strip('"') for l in open('/etc/os-release') if l.startswith('PRETTY_NAME=')), ''),
           'uptime': int(float(open('/proc/uptime').read().split()[0])), 'load': [float(x) for x in open('/proc/loadavg').read().split()[:3]],
           'cpus': os.cpu_count(), 'mem': {'total': mem.get('MemTotal', 0), 'avail': mem.get('MemAvailable', 0)},
           'swap': {'total': mem.get('SwapTotal', 0), 'free': mem.get('SwapFree', 0)},
           'disk': {'total': du.total, 'used': du.used, 'free': du.free}, 'disks': disks(c),
           'services': [{'name': n, 'active': active(n)} for n in SERVICES if exists(n) and svc_wanted(n)], 'cron': [], 'backups': [], 'versions': {}}
    out['net'] = net_stat(now)
    for f in sorted(glob.glob(S + '/cron-*.status')):
        try: t, rc = open(f).read().split(); out['cron'].append({'name': os.path.basename(f)[5:-7], 'time': int(t), 'rc': int(rc)})
        except Exception: pass
    bk = sorted(glob.glob('/var/backups/ghostnode/*'), key=os.path.getmtime, reverse=True)[:10]
    out['backups'] = [{'name': os.path.basename(b), 'size': os.path.getsize(b) if os.path.isfile(b) else 0, 'time': int(os.path.getmtime(b))} for b in bk]
    for k, d in (('webseite', c.get('WEB_DIR', '/var/www/ghostnode')), ('bot', '/opt/ghostnode/discord-bot'), ('hyperate', '/opt/ghostnode/src/vrc_nexus'),
                 ('installer', os.path.dirname(os.path.dirname(ROOT_SCRIPT)))):
        v = gitv(d)
        if v: out['versions'][k] = v
    dom = c.get('DOMAIN', '')
    for cert in ['/etc/letsencrypt/live/%s/fullchain.pem' % dom, '/etc/ghostnode/tls/fullchain.pem']:
        if os.path.exists(cert):
            rc, o = sh(['openssl', 'x509', '-enddate', '-noout', '-in', cert], 10)
            m = re.search(r'notAfter=(.*)', o)
            if m:
                rc2, o2 = sh(['date', '-d', m.group(1).strip(), '+%s'], 5)
                if rc2 == 0: out['cert'] = {'until': int(o2.strip()), 'file': cert}
            break
    # Paket-Updates nur alle 30 min zählen (apt ist langsam)
    cache = S + '/apt-upgradable'
    if not os.path.exists(cache) or now - os.path.getmtime(cache) > 1800:
        rc, o = sh(['apt-get', '-s', '-q', 'upgrade'], 120)
        open(cache, 'w').write(str(len([l for l in o.splitlines() if l.startswith('Inst ')])) if rc == 0 else '')
    try: out['apt_upgradable'] = int(open(cache).read() or -1)
    except Exception: pass
    try: out['cronlog'] = open('/var/log/ghostnode-cron.log').read().splitlines()[-25:]
    except Exception: out['cronlog'] = []
    out['reboot_required'] = os.path.exists('/var/run/reboot-required')
    try:   # Gameserver-Panel (Pelican): Versionen vom Root-Script, Dienste live
        p = json.load(open(S + '/pelican.json'))
        if p.get('installed'):
            p['queue'] = active('pelican-queue')
            p['wings'] = active('pelican-wings') if exists('pelican-wings') else None
            fu = str(p.get('fpm_unit', ''))
            p['fpm'] = active(fu) if re.fullmatch(r'php[0-9.]+-fpm', fu) else None
            out['pelican'] = p
    except Exception: pass
    try:   # Mastodon (optional): Stand vom Root-Script, Container live (Docker Compose, Projekt ghostnode-mastodon)
        m = json.load(open(S + '/mastodon.json'))
        if m.get('installed'):
            rc, o = sh(['docker', 'ps', '-a', '--filter', 'label=com.docker.compose.project=ghostnode-mastodon', '--format', '{{.Label "com.docker.compose.service"}} {{.State}}'], 10)
            m['containers'] = {} if rc else {l.split()[0]: l.split()[1] == 'running' for l in o.splitlines() if len(l.split()) == 2}
            m['unit'] = active('ghostnode-mastodon') if exists('ghostnode-mastodon') else None
            out['mastodon'] = m
    except Exception: pass
    try:   # 📝 Dokumente (CryptPad, optional): Stand vom Root-Script (ohne Geheimnisse), Dienst live
        d = json.load(open(S + '/docs.json'))
        if d.get('installed'):
            d['unit'] = active('ghostnode-docs') if exists('ghostnode-docs') else None
            out['docs'] = d
    except Exception: pass
    try:   # ☁️ Nextcloud (optional, Block „gn-nextcloud“): Stand vom Root-Script (ohne Geheimnisse), Dienst, Timer und Container live
        n = json.load(open(S + '/nextcloud.json'))
        if n.get('installed'):
            rc, o = sh(['docker', 'ps', '-a', '--filter', 'label=com.docker.compose.project=ghostnode-nextcloud', '--format', '{{.Label "com.docker.compose.service"}} {{.State}}'], 10)
            n['containers'] = {} if rc else {l.split()[0]: l.split()[1] == 'running' for l in o.splitlines() if len(l.split()) == 2}
            n['unit'] = active('ghostnode-nextcloud') if exists('ghostnode-nextcloud') else None
            n['cron'] = active('ghostnode-nextcloud-cron.timer') if os.path.exists('/etc/systemd/system/ghostnode-nextcloud-cron.timer') else None
            try: n['job'] = nct_job(json.load(open(S + '/nextcloud-werkzeug.json')), active('ghostnode-nc-werkzeug'))   # ☁️ Werkzeuge: Hintergrund-Lauf (scan alle …)
            except Exception: pass
            n['wartung_seit'], n['wartung_von'] = nct_wartung_seit()   # „Wartung an seit …“ (Werkzeuge oder Backup)
            hp = str(n.get('hauptspeicher_pfad') or '')   # Hauptspeicher Storage Box: eingehängt? live aus /proc (kein Zugriff auf die Freigabe – hängt nie)
            if n.get('hauptspeicher') == 'storagebox' and re.fullmatch(r'/[a-z0-9]+(/[a-z0-9]+)+', hp):
                try: n['hauptspeicher_eingehaengt'] = any(len(l.split()) > 2 and l.split()[1] == hp and l.split()[2] == 'cifs' for l in open('/proc/self/mounts'))
                except Exception: n['hauptspeicher_eingehaengt'] = None
                if n.get('hauptspeicher_eingehaengt'):   # Füllstand der ganzen Box live (df mit Zeitgrenze – hängt die Freigabe, bleibt der alte Wert)
                    rc, o = sh(['df', '-PB1', hp], 15)
                    f = o.splitlines()[1].split() if not rc and len(o.splitlines()) > 1 else []
                    if len(f) > 3 and f[1].isdigit() and f[2].isdigit(): n['box_gesamt'], n['box_belegt'] = int(f[1]), int(f[2])
            try:   # Belegung + Summe der Quotas (vom 10-Minuten-Abgleich, nur Zahlen)
                u = json.load(open(S + '/nextcloud-nutzung.json'))
                if isinstance(u, dict): n['nutzung'] = {k: u.get(k) for k in ('zeit', 'konten', 'belegt', 'quota_summe', 'unbegrenzt') if isinstance(u.get(k), int) and not isinstance(u.get(k), bool)}
            except Exception: pass
            out['nextcloud'] = n
    except Exception: pass
    try:   # GhostSky (optional, Block „gn-sky“): Zustand und Kontenliste ohne Mailadressen
        sk = sky_info()
        if sk: out['sky'] = sk
    except Exception: pass
    try:   # 📸 Pixelfed (optional, Block „gn-pixelfed“): Stand vom Root-Script (ohne Geheimnisse) + Dienste/Timer live
        x = json.load(open(S + '/pixelfed.json'))
        if isinstance(x, dict) and x.get('installed'):
            x['services'] = {'horizon': active('ghostnode-pixelfed-horizon'), 'kv': active('ghostnode-pixelfed-kv'),
                             'wache': active('ghostnode-pixelfed-wache.timer'), 'sync': active('ghostnode-pixelfed-sync.timer')}
            out['pixelfed'] = x
    except Exception: pass
    try:   # 💬 GhostChat (optional, Block „gn-matrix“): Stand vom Root-Script (ohne Geheimnisse) + Container/Timer live
        mx = json.load(open(S + '/matrix.json'))
        if isinstance(mx, dict) and mx.get('installed'):
            rc, o = sh(['docker', 'ps', '-a', '--filter', 'label=com.docker.compose.project=ghostnode-matrix', '--format', '{{.Label "com.docker.compose.service"}} {{.State}}'], 10)
            c = {} if rc else {l.split()[0]: l.split()[1] == 'running' for l in o.splitlines() if len(l.split()) == 2}
            mx['services'] = {'synapse': c.get('synapse'), 'db': c.get('db'), 'wache': active('ghostnode-matrix-wache.timer'), 'sync': active('ghostnode-matrix-sync.timer')}
            out['matrix'] = mx
            try:   # 🔗 Brücken (Block „gn-matrixbruecke“): Stand ohne Geheimnisse + Container/Timer live
                if os.path.getsize(S + '/matrix-bruecken.json') < 256 * 1024:
                    mb = json.load(open(S + '/matrix-bruecken.json'))
                    if isinstance(mb, dict) and mb.get('v') == 1:
                        mb['services'] = {'discord': c.get('bruecke-discord'), 'telegram': c.get('bruecke-telegram'), 'wache': active('ghostnode-matrix-bruecke.timer')}
                        out['matrix_bruecken'] = mb
            except (OSError, ValueError): pass
    except Exception: pass
    try:   # 9.7: Mailserver (ghostnode mail …): Stand vom Root-Script + Dienste, Warteschlange, Zahlen der letzten 24 h
        mi = mail_info()
        if mi: out['mail'] = mi
    except Exception: pass
    try: out['cloud'] = cloud_info()
    except Exception as e: out['cloud'] = {'configured': False, 'error': str(e)[:200]}
    try:   # 🗄 Zusatzspeicher (ghostnode speicher): Stand vom Root-Script, ohne Geheimnisse
        sp = speicher_info()
        if sp: out['speicher'] = sp
    except Exception: pass
    try:   # 📥 Umzug aus einer Cloud (ghostnode speicher import): Stand vom Root-Script, ohne Token
        si = speicher_import_info()
        if si: out['speicher_import'] = si
    except Exception: pass
    try: out['backup'] = backup_info()   # 💾 Backup-Bereich: Archive (Name/Größe/Zeit), Hooks, Verschlüsselung
    except Exception as e: out['backup'] = {'error': str(e)[:200]}
    try: out['seal_pub'] = seal_pub()   # 💾 öffentlicher Schlüssel für S3-Zugänge aus der Zentrale (privat nur root)
    except Exception: out['seal_pub'] = ''
    try:   # 🌐 eigene Nameserver (ghostnode dns)
        dn = dns_info()
        if dn: out['dns'] = dn
    except Exception: pass
    out['otp'] = os.path.exists(OTP_KEY)   # 9.6: Webseite zeigt das Feld „Server-Code“ nur, wenn der Agent ihn auch verlangt
    try: out['approvers'] = approvers_info()   # 🔐 Freigabe-Geräte (nur Fingerabdrücke)
    except Exception as e: out['approvers'] = {'state': 'fehler', 'count': 0, 'fps': [], 'error': str(e)[:200]}
    try: out['ssh'] = ssh_info()
    except Exception as e: out['ssh'] = {'error': str(e)[:200]}
    try: out['f2b'] = f2b_info()
    except Exception: out['f2b'] = []
    rc, o = sh(['ufw', 'status'], 10)
    out['ufw'] = o.strip().splitlines()[:40] if rc == 0 else []
    try:   # 9.8: eigene Freigaben (ghostnode firewall) + geschützte Ports
        fw = fw_info(out['ufw'])
        if fw: out['firewall'] = fw
    except Exception: pass
    try: out['procs'] = procs_snapshot()
    except Exception as e: out['procs'] = {'error': str(e)[:200]}
    try: out['update_info'] = upd_info()   # ⬆️ Update-Freigabe per Passkey: eingetragene Passkeys (öffentlich) + Stand je Teil
    except Exception as e: out['update_info'] = {'passkeys': {'state': 'fehler', 'count': 0, 'keys': [], 'error': str(e)[:200]}, 'teile': {}, 'checked': 0}
    try:   # 🔄 Updates (Block „gn-versionen“): Ergebnis der täglichen Prüfung – nur Anzeige, installiert wird nur von Hand
        out.update(ver_info())
    except Exception: pass
    try: safety_refresh(c, now)   # 🪧 Zwischenspeicher für das Anmeldebild
    except Exception: pass
    tmp = S + '/status.json.tmp'
    with open(tmp, 'w') as f: json.dump(out, f)
    os.chmod(tmp, 0o640); os.chown(tmp, 0, grp.getgrnam(APP_GROUP).gr_gid); os.replace(tmp, S + '/status.json')
# 9.8: Firewall (Admin → Server → 🧱 Firewall). Die Webseite darf nur genau diese Formen anfragen; das Root-Script prüft alles noch einmal.
#   fw_open    „PORT[-PORT]/PROTO[,…] QUELLE [KOMMENTAR]“  (PROTO tcp|udp|beide, QUELLE „-“ = alle oder Adresse/Netz, höchstens 6 Angaben)
#   fw_close   „PORT[-PORT]/PROTO QUELLE“
#   fw_pelican „an“|„aus“
FW_STATE = S + '/firewall.json'; FW_CONF = '/etc/ghostnode/firewall.conf'
FW_SPEC = r'[1-9][0-9]{0,4}(?:-[1-9][0-9]{0,4})?/(?:tcp|udp|beide)'
FW_SRC = r'-|[0-9A-Fa-f.:]{2,39}(?:/[0-9]{1,3})?'
FW_CMT = r'[A-Za-z0-9 äöüÄÖÜß._:()-]{1,60}'
FW_OPEN_RE = re.compile(r'(%s(?:,%s){0,5}) (%s)(?: (%s))?' % (FW_SPEC, FW_SPEC, FW_SRC, FW_CMT))
FW_CLOSE_RE = re.compile(r'(%s) (%s)' % (FW_SPEC, FW_SRC))
def fw_spec_ok(spec):
    port = spec.split('/')[0]; a, dash, b = port.partition('-'); a = int(a); b = int(b) if dash else a
    return 1 <= a <= 65535 and b <= 65535 and (not dash or (a < b and b - a + 1 <= 1000))
def fw_src_ok(src):
    if src == '-': return True
    try: return ipaddress.ip_network(src, strict=False).prefixlen > 0
    except ValueError: return False
def fw_args(act, arg):
    # → Argumente für „ghostnode firewall …“ oder None (ungültig) – nie über eine Shell
    if act == 'fw_pelican': return ['pelican', arg] if arg in ('an', 'aus') else None
    m = (FW_OPEN_RE if act == 'fw_open' else FW_CLOSE_RE).fullmatch(arg) if act in ('fw_open', 'fw_close') else None
    if not m: return None
    specs, src = m.group(1).split(','), m.group(2)
    if not all(fw_spec_ok(x) for x in specs) or not fw_src_ok(src): return None
    if act == 'fw_close': return ['zu', specs[0], '--von=' + src]
    c = m.group(3) or ''
    if len(c.encode('utf-8')) > 60 or c != c.strip() or '  ' in c: return None
    return ['auf', ','.join(specs), '--von=' + src] + (['--kommentar=' + c] if c else [])
FW_RX = {'proto': r'tcp|udp|both', 'port': r'[1-9][0-9]{0,4}(?:-[1-9][0-9]{0,4})?', 'src': r'any|[0-9A-Fa-f.:]{2,39}(?:/[0-9]{1,3})?',
         'origin': r'manual|pelican:[0-9a-f-]{1,36}', 'comment': r'[A-Za-z0-9 äöüÄÖÜß._:()-]{0,60}'}
def fw_info(ufw_lines):
    # Stand von „ghostnode firewall“ (firewall.json) – nur geprüfte Felder; ufw an/aus live aus „ufw status“
    f = json.load(open(FW_STATE, encoding='utf-8'))
    if not isinstance(f, dict): return None
    ok = lambda r: isinstance(r, dict) and all(re.fullmatch(v, str(r.get(k, ''))) for k, v in FW_RX.items())
    rules = [{k: str(r.get(k, '')) for k in FW_RX} for r in (f.get('rules') or [])[:500] if ok(r)]
    prot = [{'port': str(p.get('port')), 'label': re.sub(r'[^A-Za-z0-9 ._:(),-]', '', str(p.get('label', '')))[:40]}
            for p in (f.get('protected') or [])[:40] if isinstance(p, dict) and re.fullmatch(FW_RX['port'], str(p.get('port', '')))]
    ls = f.get('last_sync'); ch = f.get('changes')
    return {'rules': rules, 'protected': prot, 'pelican_auto': f.get('pelican_auto') is True, 'pelican': f.get('pelican') is True,
            'ufw': f.get('ufw') if f.get('ufw') in (True, False) else None, 'docker': f.get('docker') is True, 'jump': f.get('jump') is True,
            'ok': f.get('ok') is True, 'changes': ch if isinstance(ch, int) else 0, 'last_sync': ls if isinstance(ls, int) else 0,
            'notes': [re.sub(r'[^\w .:()/,-]', '', str(x))[:200] for x in (f.get('notes') or [])[:10]],
            'ufw_active': bool(ufw_lines) and ufw_lines[0].strip() == 'Status: active'}
def fw_auto_on():
    # Pelican-Automatik: Standard an, sobald Pelican eingerichtet ist („ghostnode firewall pelican aus“ schaltet ab)
    if not os.path.exists('/etc/ghostnode/pelican.conf'): return False
    v = ''
    try:
        for l in open(FW_CONF):
            m = re.fullmatch(r"FW_PELICAN='([01])'", l.strip())
            if m: v = m.group(1)
    except FileNotFoundError: pass
    return v != '0'
def fw_tick():
    # jede Minute im Hintergrund „ghostnode firewall tick“ – das Root-Script wendet nur an, wenn sich die Zuweisungen geändert haben
    if not (fw_auto_on() or os.path.exists(S + '/firewall-pelican.hash')): return False
    subprocess.Popen(['bash', ROOT_SCRIPT, 'firewall', 'tick'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# ---- 🌐 DNS (eigene Nameserver, Block „gn-dns“ im Root-Script) – Zentrale → Bereich „🌐 DNS“. Eigener Abschnitt: nur Prüfen der
# Aufträge und Zusammenstellen der Argumente (einzeln, nie über eine Shell); jede Angabe prüft das Root-Script danach noch einmal.
#   dns_export | dns_sync                       (kein Argument)
#   dns_zone_add „DOMAIN [ghostnode|leer]“ · dns_zone_del / dns_check / dns_takeover_on „DOMAIN“ · dns_dnssec „DOMAIN an|aus|status“
#   dns_takeover „DOMAIN [name,name…]“ · dns_import „DOMAIN ID“ (Datei requests/dnsimport-ID.zone)
#   dns_rr_add „D|NAME|TYP|TTL|WERT“ · dns_rr_del „D|NAME|TYP|[WERT]“ · dns_rr_edit „D|NAME|TYP|ALT|TTL|NEU“  (Werte ohne " \ |)
#   dns_spiel_add „NAME DIENST ZIEL PORT PRIO GEWICHT cname|ohne“ · dns_spiel_check „NAME DIENST“   (DIENST minecraft|ts3|mumble; NAME voll, ZIEL relativ oder voll mit Punkt)
#   dns_ext_add „NS-NAME IP[,IP…] tsig|ohne [TRANSFER-IP,…]“ · dns_ext_del „NS-NAME“   (externe Sekundär-Nameserver, nur RootAdmins)
DNS_JSON = S + '/dns/dns.json'; DNS_CONF_F = '/etc/ghostnode/dns/dns.conf'
DNS_DOM_RE = re.compile(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}')
DNS_LBL = r'[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?'
DNS_NAME_RE = re.compile(r'@|\*|(?:\*\.)?%s(?:\.%s)*' % (DNS_LBL, DNS_LBL))
DNS_TYPES = ('A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS')
DNS_SPIEL = ('minecraft', 'ts3', 'mumble')   # nur Dienste, deren Programm SRV selbst auflöst (wie im Root-Script)
DNS_VAL_RE = re.compile(r'[\x20\x21\x23-\x5b\x5d-\x7b\x7d\x7e]{1,2048}')   # druckbar ohne " \ |
def dns_dom_ok(d): return bool(DNS_DOM_RE.fullmatch(d or '')) and len(d) <= 200
def dns_name_ok(n): return bool(DNS_NAME_RE.fullmatch(n or '')) and len(n) <= 253
def dns_val_ok(v): return bool(DNS_VAL_RE.fullmatch(v or '')) and not v.startswith('-') and v.strip() == v
def dns_ttl_ok(t): return bool(re.fullmatch(r'[1-9][0-9]{1,5}', t or '')) and 60 <= int(t) <= 604800
def dns_ips_ok(s):
    # 1–4 Adressen durch Komma, IPv4 ohne führende Nullen oder IPv6 (klein, Kurzform wie von der Webseite), keine Netze, nicht 0.0.0.0/::, keine Doppelten
    import ipaddress
    p = (s or '').split(',')
    if not 1 <= len(p) <= 4 or len(set(p)) != len(p): return False
    for x in p:
        if re.fullmatch(r'(?:0|[1-9][0-9]{0,2})(?:\.(?:0|[1-9][0-9]{0,2})){3}', x):
            if any(int(o) > 255 for o in x.split('.')) or x == '0.0.0.0': return False
        elif re.fullmatch(r'[0-9a-f:]{2,39}', x) and ':' in x:
            try: a = ipaddress.IPv6Address(x)
            except ValueError: return False
            if a.is_unspecified or a.compressed != x: return False
        else: return False
    return True
def dns_action(act, arg):
    # → (Befehl, Zeit) für dns_*-Aufträge, None für alle anderen
    if not act.startswith('dns_'): return None
    bad = (['sh', '-c', 'echo "Ungültige DNS-Angabe"; exit 1'], 5)
    R = ['bash', ROOT_SCRIPT, 'dns']
    if act in ('dns_export', 'dns_sync'):
        return (R + (['export'] if act == 'dns_export' else ['sekundaer', 'zonen-sync']), 300) if arg == '' else bad
    if act in ('dns_rr_add', 'dns_rr_del', 'dns_rr_edit'):
        p = arg.split('|')
        if len(p) < 4 or not dns_dom_ok(p[0]) or not dns_name_ok(p[1]) or p[2] not in DNS_TYPES: return bad
        d, n, t = p[0], p[1], p[2]
        if act == 'dns_rr_add':
            if len(p) != 5 or not dns_ttl_ok(p[3]) or not dns_val_ok(p[4]): return bad
            return (R + ['eintrag', 'add', '--ttl=' + p[3], '--', d, n, t, p[4]], 120)
        if act == 'dns_rr_del':
            if len(p) != 4 or (p[3] != '' and not dns_val_ok(p[3])): return bad
            return (R + ['eintrag', 'del', '--', d, n, t] + ([p[3]] if p[3] else []), 120)
        if len(p) != 6 or not dns_val_ok(p[3]) or not dns_ttl_ok(p[4]) or not dns_val_ok(p[5]): return bad
        return (R + ['eintrag', 'aendern', '--ttl=' + p[4], '--', d, n, t, p[3], p[5]], 120)
    if act in ('dns_spiel_add', 'dns_spiel_check'):   # 🎮 Spiel-Adresse: Name voll (mc.beispiel.org), Dienst aus fester Liste
        p = arg.split(' ')
        if len(p) < 2 or not dns_dom_ok(p[0]) or p[1] not in DNS_SPIEL: return bad
        if act == 'dns_spiel_check': return (R + ['spiel', 'pruefen', '--', p[0], p[1]], 120) if len(p) == 2 else bad
        if len(p) != 7 or not re.fullmatch(r'@|%s(?:\.%s)*\.?' % (DNS_LBL, DNS_LBL), p[2]) or len(p[2]) > 253: return bad
        if not re.fullmatch(r'[1-9][0-9]{0,4}', p[3]) or int(p[3]) > 65535: return bad
        if not all(re.fullmatch(r'0|[1-9][0-9]{0,4}', x) and int(x) <= 65535 for x in p[4:6]) or p[6] not in ('cname', 'ohne'): return bad
        return (R + ['spiel', '--prio=' + p[4], '--gewicht=' + p[5]] + (['--ohne-cname'] if p[6] == 'ohne' else []) + ['--', p[0], p[1], p[2], p[3]], 120)
    p = arg.split(' ')
    if not p or not dns_dom_ok(p[0]): return bad
    d = p[0]
    if act == 'dns_zone_add':
        if len(p) > 2 or (len(p) == 2 and p[1] not in ('ghostnode', 'leer')): return bad
        return (R + ['domain', 'add', '--vorlage=' + (p[1] if len(p) == 2 else 'ghostnode'), '--', d], 300)
    if act in ('dns_zone_del', 'dns_check', 'dns_takeover_on'):
        if len(p) != 1: return bad
        if act == 'dns_zone_del': return (R + ['domain', 'remove', '--', d], 300)
        if act == 'dns_check': return (R + ['pruefen', '--', d], 300)
        return (R + ['uebernehmen', '--aus-vorschau', '--aktivieren', '--', d], 300)
    if act == 'dns_dnssec':
        if len(p) != 2 or p[1] not in ('an', 'aus', 'status'): return bad
        return (R + ['dnssec', p[1]] + (['--ja'] if p[1] == 'aus' else []) + ['--', d], 300)   # „aus“: die Zentrale verlangt die Bestätigung „DS gelöscht“
    if act == 'dns_takeover':
        if len(p) > 2: return bad
        names = [x for x in (p[1].split(',') if len(p) == 2 else []) if x]
        if len(names) > 40 or not all(dns_name_ok(x) and x not in ('@', '*') for x in names): return bad
        return (R + ['uebernehmen'] + (['--namen=' + ','.join(names)] if names else []) + ['--', d], 900)
    if act == 'dns_import':
        if len(p) != 2 or not re.fullmatch(r'[0-9a-f]{16}', p[1]): return bad
        return (R + ['import', '--web-datei=' + p[1], '--', d], 300)
    if act == 'dns_ext_add':   # d = Name des externen Nameservers
        if len(p) not in (3, 4) or not dns_ips_ok(p[1]) or p[2] not in ('tsig', 'ohne') or (len(p) == 4 and not dns_ips_ok(p[3])): return bad
        return (R + ['sekundaer', 'extern', 'add', '--ip=' + p[1]] + (['--transfer-ip=' + p[3]] if len(p) == 4 else [])
                + ['--tsig' if p[2] == 'tsig' else '--ohne-tsig', '--', d], 600)
    if act == 'dns_ext_del':
        if len(p) != 1: return bad
        return (R + ['sekundaer', 'extern', 'entfernen', '--', d], 600)
    return bad
def dns_info():
    # Stand der eigenen Nameserver (vom Root-Script geschrieben, ohne Schlüssel) + ob Knot gerade läuft
    try:
        if os.path.getsize(DNS_JSON) > 8 * 1024 * 1024: return {'error': 'dns.json zu groß'}
        j = json.load(open(DNS_JSON))
    except (FileNotFoundError, ValueError): return None
    if not isinstance(j, dict): return None
    j['knot'] = active('knot') if exists('knot') else False
    return j
def dns_tick():
    # alle 10 Minuten im Hintergrund „ghostnode dns export“ (Serial ns1/ns2, DS) – nur, wenn eingerichtet
    if not os.path.exists(DNS_CONF_F): return False
    try: age = time.time() - os.path.getmtime(DNS_JSON)
    except FileNotFoundError: age = 1e9
    if age < 600: return False
    subprocess.Popen(['bash', ROOT_SCRIPT, 'dns', 'export'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# ---- Ende DNS
SECRET_MASK = re.compile(r"(?i)(pass(?:wor[dt])?|passwd|supw|secret|geheimnis|token|api[-_]?key)([^\n=:]{0,40}?)(\sset to\s|\s*[=:]\s*)(['\"]?)([^\s'\",;]{6,})")
IPRE = re.compile(r'^([0-9]{1,3}\.){3}[0-9]{1,3}$|^[0-9a-fA-F:]{2,39}$')
# >>> gn-superuser-agent: Zentrale → 👑 RootAdmin ernennen/entfernen (Tests: tools/tests/superuser_root_test.sh)
#   superuser_add „NAME“ → ghostnode rootadmin add NAME     superuser_del „NAME“ → ghostnode rootadmin -d NAME (nie --force)
# Nur RootAdmins (SUPERUSER_ONLY – normale Admins auch mit Server-Code nie); Passwort + 2FA + Ziel-Prüfung (Konto, 2FA, Recht
# system.manage) macht die Webseite. Hier noch einmal: Name wie im Root-Script (Buchstaben, Ziffern, _ . -; 3–32; nicht mit . oder - am Anfang), nicht doppelt
# ernennen, nur eingetragene entfernen und nie den letzten RootAdmin (das Root-Script prüft beides selbst noch einmal).
SU_ACTIONS = {'superuser_add', 'superuser_del'}
def su_name_ok(n):
    import unicodedata
    cat = lambda c: unicodedata.category(c)[0]
    return isinstance(n, str) and 3 <= len(n) <= 32 and (n[0] == '_' or cat(n[0]) in 'LN') and all(c in '_.-' or cat(c) in 'LN' for c in n)
def su_names():
    try: lines = open(SUPERUSERS, encoding='utf-8', errors='replace').read().splitlines()
    except FileNotFoundError: return []
    out = []
    for l in lines:
        n = l.strip().lstrip('@').lower()
        if n and not l.lstrip().startswith('#') and n not in out: out.append(n)
    return out
def su_action(act, arg):
    err = lambda m: (['sh', '-c', 'echo "$1"; exit 1', 'sh', m], 5)   # Meldung als Argument, nie in den Befehl eingesetzt
    if not su_name_ok(arg): return err('Ungültiger Benutzername')
    have = su_names()
    if act == 'superuser_add':
        if arg.lower() in have: return err('Ist schon RootAdmin')
        return (['bash', ROOT_SCRIPT, 'superuser', 'add', arg], 600)
    if arg.lower() not in have: return err('Ist kein RootAdmin')
    if not [x for x in have if x != arg.lower()]: return err('Der letzte RootAdmin wird nie aus der Zentrale entfernt (nur im Terminal mit --force)')
    return (['bash', ROOT_SCRIPT, 'superuser', '-d', arg], 600)
# <<< gn-superuser-agent
# >>> gn-nctool-agent
# ☁️ Nextcloud → Werkzeuge (Zentrale, inc/admin/nextcloud_tools.php): Auftrag „nc_tool“, Argument „NAME [WERT …]“ → bash ROOT_SCRIPT nextcloud werkzeug NAME WERT…
# Nur diese Namen und Formen; jeder Wert wird hier geprüft (gleiche Regeln wie nc_tool_cmd im Root-Script und nct_arg_ok auf der Webseite), einzeln
# übergeben, nie an eine Shell. Nie ein freier occ-Befehl. Nur RootAdmins: 2FA abschalten, in Gruppen aufnehmen, Protokoll, Scan/Papierkorb/Versionen
# ALLER Konten. Zu jedem Auftrag reicht der Agent GN_NCT_VON=web durch und GN_NCT_SU=1 nur, wenn er den Auftraggeber selbst als RootAdmin geprüft hat –
# das Root-Script schützt damit Konten der Nextcloud-Gruppe admin (echte Gruppenliste per occ user:info) vor normalen Admins.
NCT_UID = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}')
NCT_MAIL = re.compile(r'[A-Za-z0-9_%+](?:[A-Za-z0-9._%+-]{0,62}[A-Za-z0-9_%+-])?@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}')
NCT_QUOTA = re.compile(r'none|default|[1-9][0-9]{0,4}(?:MB|GB|TB)')
def _nct_uid(v): return bool(NCT_UID.fullmatch(v)) and (v.lower() != 'alle' or v == 'alle')   # „ALLE“/„Alle“ nie (Verwechslung mit alle)
NCT_ADMIN_NAME = 'notfall-admin'   # Notfall-Admin (NC_ADMIN_NAME im Root-Script): nie deaktivieren – Nextcloud vergleicht Kennungen ohne Groß-/Kleinschreibung
NCT_SHARE = re.compile(r'(\\?/(?:index\.php\\?/)?s\\?/)[A-Za-z0-9]{4,}')   # auch JSON-Schreibweise \/s\/<Token> (N4)
def nct_mask(o): return NCT_SHARE.sub(r'\1•••', SECRET_MASK.sub(r'\1\2\3\4•••', o))   # Geheimnisse + Freigabe-Links (/s/<Token>)
def _nct_group(v): return bool(NCT_UID.fullmatch(v)) and v.lower() != 'admin'
def _nct_mail(v): return len(v) <= 254 and '..' not in v and bool(NCT_MAIL.fullmatch(v))
def _nct_num(lo, hi): return lambda v: bool(re.fullmatch(r'[1-9][0-9]{0,2}', v)) and lo <= int(v) <= hi
def _nct_lit(*w): return lambda v: v in w
NCT_TOOLS = {   # Name: (erlaubte Formen der Werte, Zeit in s)
    'status': ([()], 120), 'pruefen': ([()], 300), 'apps': ([()], 120), 'app_updates': ([()], 300), 'gruppen': ([()], 120), 'jobs': ([()], 120),
    'extern': ([()], 120), 'benutzer': ([(), (_nct_num(1, 999),)], 120), 'benutzer_info': ([(_nct_uid,)], 120), 'log': ([(), (_nct_num(1, 50),)], 120),
    'zweifaktor_status': ([(_nct_uid,)], 120), 'hintergrund': ([()], 30),
    'wartung': ([(_nct_lit('an', 'aus'),)], 180), 'db': ([()], 1800), 'reparieren': ([(), (_nct_lit('teuer'),)], 1800),
    'scan': ([(_nct_uid,)], 3600), 'aufraeumen': ([()], 1800), 'papierkorb': ([(_nct_uid,)], 1800), 'versionen': ([(_nct_uid,)], 1800),
    'app_update': ([()], 900), 'appstore': ([(_nct_lit('status', 'an', 'aus'),), (_nct_lit('an'), _nct_num(5, 480))], 180), 'mimetype': ([()], 600),
    'aktivieren': ([(_nct_uid,)], 120), 'deaktivieren': ([(_nct_uid,)], 120), 'email': ([(_nct_uid, _nct_mail)], 120), 'quota': ([(_nct_uid, lambda v: bool(NCT_QUOTA.fullmatch(v)))], 120),
    'gruppe_rein': ([(_nct_uid, _nct_group)], 120), 'gruppe_raus': ([(_nct_uid, _nct_group)], 120), 'zweifaktor_aus': ([(_nct_uid,)], 300)}
def nct_parse(arg):
    # → (Name, [Werte]) oder None
    if not isinstance(arg, str) or not arg or len(arg) > 400 or arg != arg.strip() or '  ' in arg: return None
    p = arg.split(' '); name, vals = p[0], p[1:]
    if name not in NCT_TOOLS: return None
    for form in NCT_TOOLS[name][0]:
        if len(form) == len(vals) and all(chk(v) for chk, v in zip(form, vals)):
            if name == 'deaktivieren' and vals[0].lower() == NCT_ADMIN_NAME: return None
            return name, vals
    return None
def nct_su_only(arg):
    p = nct_parse(arg)
    if p is None: return True   # unbekannt → so streng wie möglich (wird ohnehin abgelehnt)
    return p[0] in ('zweifaktor_aus', 'gruppe_rein', 'log') or (p[0] in ('papierkorb', 'versionen', 'scan') and p[1] == ['alle'])
def nct_env(cmd, by, fgnote=''):
    # Herkunft + (nur wenn hier selbst geprüft) RootAdmin-Merkmal für das Root-Script. Sind Freigabe-Geräte eingetragen, gilt das Merkmal
    # nur mit bestätigter Freigabe – sonst könnte eine übernommene Webseite mit by=<RootAdmin> Konten der Gruppe admin ändern (N1).
    # Vererbte GN_NCT_* aus der Umgebung des Agents werden nie weitergereicht (N3).
    su = superuser_ok(by)[0] and (approvers()[0] == 'aus' or bool(fgnote))
    return ['env', '-u', 'GN_NCT_SU', '-u', 'GN_NCT_BG', 'GN_NCT_VON=web'] + (['GN_NCT_SU=1'] if su else []) + cmd
def nct_action(arg):
    p = nct_parse(arg)
    if p is None: return (['sh', '-c', 'echo "Ungültiges Nextcloud-Werkzeug oder ungültige Angabe"; exit 1'], 5)
    return (['bash', ROOT_SCRIPT, 'nextcloud', 'werkzeug', p[0]] + p[1], NCT_TOOLS[p[0]][1])
def nct_job(j, running=None):
    # Stand eines Hintergrund-Laufs (nextcloud-werkzeug.json) – nur geprüfte Felder; „läuft“ ohne aktive Einheit = abgebrochen (z. B. SIGKILL)
    if not isinstance(j, dict) or j.get('state') not in ('läuft', 'ok', 'Fehler'): return None
    t = j.get('time'); st = j['state']
    if st == 'läuft' and running is False: st = 'abgebrochen'
    return {'state': st, 'msg': str(j.get('msg', ''))[:200], 'time': t if isinstance(t, int) and not isinstance(t, bool) and 0 <= t < 10**11 else 0,
            'out': nct_mask(str(j.get('out', ''))[-4000:])}
def nct_wartung_seit():
    # → (Zeitpunkt, 'werkzeuge'|'backup') oder (None, None): „wartung an“ über die Werkzeuge (Datei vom Root-Script) bzw. Marke des Backups (Änderungszeit)
    try:
        v = open(S + '/nc-wartung-seit').read(20).strip()
        if re.fullmatch(r'[0-9]{9,11}', v): return int(v), 'werkzeuge'
    except (OSError, UnicodeDecodeError): pass
    try: return int(os.stat(S + '/nc-backup-wartung').st_mtime), 'backup'
    except OSError: return None, None
# <<< gn-nctool-agent
# >>> gn-dienste-agent
# 🧩 Zentrale → Dienste (inc/admin/dienste_tab.php): Auftrag „dienst“, Argument „DIENST BEFEHL [WERT …]“ (DIENST = mastodon | pixelfed | darkroom)
# → bash ROOT_SCRIPT DIENST … (Block „gn-dienste“, server/module/70-dienste.sh). Nur diese Befehle und Formen; jeder Wert wird hier geprüft (gleiche
# Regeln wie dst_parse auf der Webseite und dst_* im Root-Script), einzeln übergeben, nie an eine Shell, nie Passwörter. Nur RootAdmins (auch mit
# Server-Code nie normale Admins): alles, was Schutz senkt – Rollen, entsperren, E-Mail bestätigen, Anträge freigeben, Domains freigeben,
# Registrierung prüfen/offen, Föderation an, Instagram-Import an. Darkroom: nie Föderation, nie Domain-Befehle.
DST_SVCS = ('mastodon', 'pixelfed', 'darkroom')
DST_NAME = {'mastodon': re.compile(r'[A-Za-z0-9_]{1,30}'), 'pixelfed': re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,29}'), 'darkroom': re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,29}')}
DST_QUERY = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_.-]{0,29}')
DST_DOM = re.compile(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}')
def _dst_int(lo, hi): return lambda v: bool(re.fullmatch(r'0|[1-9][0-9]{0,3}', v)) and lo <= int(v) <= hi
DST_SET = {'reg': ('--registrierung=', lambda v: v in ('aus', 'pruefung', 'offen')), 'fed': ('--foederation=', lambda v: v in ('an', 'aus')),
           'bild': ('--bild-mb=', _dst_int(1, 500)), 'video': ('--video-mb=', _dst_int(0, 500)), 'bio': ('--bio=', _dst_int(1, 2000)),
           'name': ('--name=', _dst_int(1, 100)), 'text': ('--bildtext=', _dst_int(1, 5000)), 'album': ('--album=', _dst_int(1, 20)), 'import': ('--import=', lambda v: v in ('an', 'aus'))}
DST_USER_CMDS = ('sperren', 'entsperren', 'bestaetigen', 'freigeben')
def dst_parse(arg):
    # → (Dienst, Befehl, [Werte], Art) oder None. Art: lesen | aendern | su (nur RootAdmins)
    if not isinstance(arg, str) or not arg or len(arg) > 300 or arg != arg.strip() or '  ' in arg or not re.fullmatch(r'[\x21-\x7e ]+', arg): return None
    p = arg.split(' ')
    if len(p) < 2 or p[0] not in DST_SVCS: return None
    svc, cmd, v = p[0], p[1], p[2:]
    nm = lambda x: bool(DST_NAME[svc].fullmatch(x))
    if cmd in ('zahlen', 'antraege', 'domliste') and not v:
        if cmd == 'domliste' and svc == 'darkroom': return None
        return svc, cmd, v, 'lesen'
    if cmd == 'suche' and len(v) == 1 and DST_QUERY.fullmatch(v[0]): return svc, cmd, v, 'lesen'
    if cmd == 'rolle' and len(v) == 2 and nm(v[0]) and v[1] in (('admin', 'moderator', 'keine') if svc == 'mastodon' else ('admin', 'keine')): return svc, cmd, v, 'su'
    if cmd in DST_USER_CMDS and len(v) == 1 and nm(v[0]): return svc, cmd, v, 'aendern' if cmd == 'sperren' else 'su'
    if cmd in ('domsperren', 'domfreigeben') and svc != 'darkroom' and len(v) == 1 and len(v[0]) <= 253 and DST_DOM.fullmatch(v[0]):
        return svc, cmd, v, 'aendern' if cmd == 'domsperren' else 'su'
    if cmd in ('cache', 'abgleich') and not v: return svc, cmd, v, 'aendern'
    if cmd == 'medien' and ((svc == 'mastodon' and len(v) == 1 and re.fullmatch(r'[1-9][0-9]?', v[0]) and 7 <= int(v[0]) <= 90) or (svc != 'mastodon' and not v)): return svc, cmd, v, 'aendern'
    if cmd == 'einstellen' and 1 <= len(v) <= len(DST_SET):
        seen = {}
        for t in v:
            k, sep, x = t.partition('=')
            if not sep or k in seen or k not in DST_SET or not DST_SET[k][1](x): return None
            if svc == 'mastodon' and k != 'reg': return None   # Mastodon: Grenzen fest eingebaut, Föderation nicht hier
            if svc == 'darkroom' and k == 'fed': return None    # 🔞 Föderation immer aus
            seen[k] = x
        su = seen.get('reg') in ('pruefung', 'offen') or seen.get('fed') == 'an' or seen.get('import') == 'an'
        return svc, cmd, v, 'su' if su else 'aendern'
    return None
def dst_su_only(arg):
    p = dst_parse(arg)
    return True if p is None else p[3] == 'su'   # unbekannt → so streng wie möglich (wird ohnehin abgelehnt)
def dst_action(arg):
    p = dst_parse(arg)
    if p is None: return (['sh', '-c', 'echo "Ungültiger Dienst-Auftrag oder ungültige Angabe"; exit 1'], 5)
    svc, cmd, v, kind = p
    if cmd == 'zahlen': a, t = ['zahlen'], 300
    elif cmd in ('suche', 'antraege', 'rolle') + DST_USER_CMDS: a, t = ['benutzer', cmd] + v, 300
    elif cmd == 'domliste': a, t = ['domain', 'liste'], 300
    elif cmd in ('domsperren', 'domfreigeben'): a, t = ['domain', cmd[3:]] + v, 300
    elif cmd == 'cache': a, t = ['pflege', 'cache'], 900
    elif cmd == 'medien': a, t = ['pflege', 'medien'] + v, 3600
    elif cmd == 'abgleich': a, t = (['admin-abgleich'] if svc == 'mastodon' else ['sync']), 900
    else: a, t = ['einstellen'] + sorted(DST_SET[k][0] + x for k, _, x in (tk.partition('=') for tk in v)) + ['--yes'], 1800
    return (['bash', ROOT_SCRIPT, svc] + a, t)
# <<< gn-dienste-agent
# >>> gn-ghostsky-agent
# GhostSky (Zentrale → GhostSky, inc/admin/ghostsky_tab.php): Auftrag „ghostsky“, Argument nur in diesen Formen (gleiche Regeln wie gsky_parse auf der
# Webseite; das Root-Script, Block „gn-sky“, prüft ein drittes Mal):
#   liste | anlegen NAME TICKET [reserviert] | sperren K | entsperren K ja | abmelden K ja | passwort K | name K HANDLE ja [reserviert]
# TICKET ist nur ein Abholschein: die E-Mail-Adresse steht nie im Auftrag, das Root-Script holt sie einmalig von der Webseite. Passwörter nie
# (anlegen/passwort/abmelden laufen mit --per-mail). Löschen gibt es hier nicht. Nur RootAdmins (job_allowed: nie Server-Code/Fremd-Freigabe).
SKY_NEW_RE = re.compile(r'[a-z0-9][a-z0-9-]{1,16}[a-z0-9]')
SKY_HANDLE_RE = re.compile(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]')
SKY_TICKET_RE = re.compile(r'[0-9a-f]{32}')
def _sky_new(v): return bool(SKY_NEW_RE.fullmatch(v)) and '--' not in v
def _sky_handle(v): return len(v) <= 253 and bool(SKY_HANDLE_RE.fullmatch(v))
def _sky_k(v): return bool(SKY_NEW_RE.fullmatch(v)) or _sky_handle(v)
def sky_parse(arg):
    # → (Befehl, [Werte], Art) oder None. Art: lesen | aendern | su
    if not isinstance(arg, str) or not arg or len(arg) > 600 or arg != arg.strip() or '  ' in arg or not re.fullmatch(r'[a-z0-9. -]+', arg): return None
    p = arg.split(' ')
    cmd, v = p[0], p[1:]; n = len(v)
    if cmd == 'liste' and n == 0: return cmd, v, 'lesen'
    if cmd == 'anlegen' and n in (2, 3) and _sky_new(v[0]) and SKY_TICKET_RE.fullmatch(v[1]) and (n == 2 or v[2] == 'reserviert'): return cmd, v, 'su'
    if cmd in ('sperren', 'passwort') and n == 1 and _sky_k(v[0]): return cmd, v, 'aendern'
    if cmd == 'abmelden' and n == 2 and _sky_k(v[0]) and v[1] == 'ja': return cmd, v, 'aendern'
    if cmd == 'entsperren' and n == 2 and _sky_k(v[0]) and v[1] == 'ja': return cmd, v, 'su'
    if cmd == 'name' and n in (3, 4) and _sky_k(v[0]) and (_sky_new(v[1]) or _sky_handle(v[1])) and v[2] == 'ja' and (n == 3 or v[3] == 'reserviert'): return cmd, v, 'su'
    return None
def sky_su_only(arg):
    p = sky_parse(arg)
    return True if p is None else p[2] == 'su'   # unbekannt → so streng wie möglich (wird ohnehin abgelehnt)
def sky_action(arg):
    p = sky_parse(arg)
    if p is None: return (['sh', '-c', 'echo "Ungültiger GhostSky-Auftrag oder ungültige Angabe"; exit 1'], 5)
    cmd, v, _ = p
    t = 900
    if cmd == 'liste': a, t = ['liste'], 120
    elif cmd == 'anlegen': a = ['anlegen', v[0], '--per-mail', '--email-auftrag=' + v[1]] + (['--reserviert'] if len(v) == 3 else [])
    elif cmd == 'sperren': a, t = ['sperren', v[0]], 300
    elif cmd == 'passwort': a, t = ['passwort', v[0], '--per-mail'], 300
    elif cmd == 'abmelden': a = ['abmelden', v[0], '--per-mail']
    elif cmd == 'entsperren': a = ['entsperren', v[0]]
    else: a = ['name', v[0], v[1], '--ja'] + (['--reserviert'] if len(v) == 4 else [])
    return (['bash', ROOT_SCRIPT, 'sky', 'konto'] + a, t)
# Stand für die Zentrale (status.json): nur Zustand, Version, Adresse, Mailversand ja/nein und Konten als Name/DID/Status – nie Mailadressen oder Schlüssel
SKY_ENV_FILE = '/etc/ghostnode/sky.env'; SKY_PUBLIC_FILE = '/etc/ghostnode/sky.public'; SKY_KONTEN_FILE = '/etc/ghostnode/sky.konten'
SKY_DIR_PATH = '/opt/ghostnode/sky'; SKY_HEALTH_URL = 'http://127.0.0.1:18180/xrpc/_health'
def _sky_read(f):
    try:
        with open(f, encoding='utf-8', errors='replace') as h: return h.read(262144)
    except OSError: return ''
def sky_health():
    import urllib.request
    try:
        op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        with op.open(SKY_HEALTH_URL, timeout=3) as r: return b'"version"' in r.read(2000)
    except Exception: return False
def sky_info():
    compose = _sky_read(SKY_DIR_PATH + '/docker-compose.yml')
    env = _sky_read(SKY_ENV_FILE)
    if not compose or not env: return None
    m = re.search(r'^    image: \S+:([0-9]+\.[0-9]+\.[0-9]+)@', compose, re.M)
    u = re.search(r"^SKY_URL='https://([a-z0-9.-]{4,253})'$", _sky_read(SKY_PUBLIC_FILE), re.M)
    host = u.group(1) if u else ''
    konten = []
    for line in _sky_read(SKY_KONTEN_FILE).splitlines():
        f = line.split()
        if len(f) != 3 or f[2] not in ('ok', 'gesperrt') or not _sky_k(f[0]) or not re.fullmatch(r'did:(?:plc:[a-z2-7]{24}|web:[a-z0-9.-]{1,200})', f[1]): continue
        konten.append({'name': f[0], 'handle': f[0] if '.' in f[0] else (f[0] + '.' + host if host else f[0]), 'did': f[1], 'status': f[2]})
    state = 'aus' if os.path.exists(SKY_DIR_PATH + '/aus') else ('an' if sky_health() else 'stumm')
    return {'installed': True, 'state': state, 'version': m.group(1) if m else '', 'host': host, 'mail': bool(re.search(r"^PDS_EMAIL_SMTP_URL='.+'$", env, re.M)),
            'anzahl': len(konten), 'konten': konten[:500]}
# <<< gn-ghostsky-agent
# >>> gn-matrixbruecke-agent
# 🔗 GhostChat ↔ Discord/Telegram (Zentrale → Server, Karte „🔗 GhostChat-Brücken“, inc/admin/matrix_bruecken_card.php): Auftrag „matrix_bruecke“,
# Argument „BRÜCKE an|aus“ | „BRÜCKE verbinden !RAUM FERN“ | „BRÜCKE trennen !RAUM“ → bash ROOT_SCRIPT matrix bruecke … (Block „gn-matrixbruecke“ prüft
# ein drittes Mal – 🔞, Verschlüsselung, Webseite). Nur RootAdmins/Besitzerin (SUPERUSER_ONLY; job_allowed: nie Server-Code/Fremd-Freigabe). Tokens nie.
MXB_ROOM = re.compile(r'!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+/-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?)')
MXB_REMOTE = {'discord': re.compile(r'[0-9]{15,21}'), 'telegram': re.compile(r'-?[0-9]{1,20}|(?:channel|chat):[0-9]{1,15}')}
def mxb_parse(arg):
    # → [Brücke, Befehl, Werte…] oder None
    if not isinstance(arg, str) or len(arg) > 320 or arg != arg.strip() or '  ' in arg: return None
    p = arg.split(' ')
    if len(p) < 2 or p[0] not in MXB_REMOTE: return None
    if p[1] in ('an', 'aus') and len(p) == 2: return p
    if p[1] == 'trennen' and len(p) == 3 and MXB_ROOM.fullmatch(p[2]): return p
    if p[1] == 'verbinden' and len(p) == 4 and MXB_ROOM.fullmatch(p[2]) and MXB_REMOTE[p[0]].fullmatch(p[3]): return p
    return None
def mxb_action(arg):
    p = mxb_parse(arg)
    if p is None: return (['sh', '-c', 'echo "Ungültiger Brücken-Auftrag oder ungültige Angabe"; exit 1'], 5)
    return (['bash', ROOT_SCRIPT, 'matrix', 'bruecke'] + p, 900)
# <<< gn-matrixbruecke-agent
# >>> gn-regeln-agent
# 📜 Regel-Zentrale (Zentrale → 📜 Regeln, inc/modules/regeln.php): Auftrag „regeln“, Argument NUR der Zielname (nie Regeltext) → bash ROOT_SCRIPT
# DIENST regeln … (Block „gn-regeln“, server/module/73-regeln.sh) – das Root-Script holt die Regeln selbst von der Webseite und gibt sie nur über
# stdin weiter. 🔞-Ziele (Darkroom, 🔞-Räume von GhostChat) nur RootAdmins/Besitzerin – nie mit Server-Code oder Fremd-Freigabe (job_allowed).
RZ_ARGS = {'mastodon': ['mastodon', 'regeln'], 'pixelfed': ['pixelfed', 'regeln'], 'darkroom': ['darkroom', 'regeln'],
           'matrix sfw': ['matrix', 'regeln', 'sfw'], 'matrix 18': ['matrix', 'regeln', '18']}
RZ_18 = ('darkroom', 'matrix 18')
def rz_action(arg):
    if not isinstance(arg, str) or arg not in RZ_ARGS: return (['sh', '-c', 'echo "Ungültiges Regel-Ziel"; exit 1'], 5)
    return (['bash', ROOT_SCRIPT] + RZ_ARGS[arg], 900)
# <<< gn-regeln-agent
def special_action(act, arg):
    # nur diese Aufträge mit Argument – jedes Argument wird streng geprüft, nie an eine Shell gegeben
    if act == 'nc_tool': return nct_action(arg)   # ☁️ Nextcloud-Werkzeuge (Block gn-nctool-agent)
    if act == 'dienst': return dst_action(arg)   # 🧩 Zentrale → Dienste (Block gn-dienste-agent)
    if act == 'ghostsky': return sky_action(arg)   # GhostSky-Konten (Block gn-ghostsky-agent)
    if act == 'matrix_bruecke': return mxb_action(arg)   # 🔗 GhostChat-Brücken (Block gn-matrixbruecke-agent)
    if act == 'regeln': return rz_action(arg)   # 📜 Regeln verteilen (Block gn-regeln-agent)
    if act in ('superuser_add', 'superuser_del'): return su_action(act, arg)   # 👑 eigener Abschnitt gn-superuser-agent (Namen hier als Text: Tests laden special_action allein)
    if act == 'ssh_key_add':
        if not KEYRE.match(arg.strip()): return (['sh', '-c', 'echo "Ungültiger SSH-Schlüssel (erwartet: ssh-ed25519 AAAA… Name)"; exit 1'], 10)
        return ([sys.executable, __file__, '--key-add', arg.strip()], 30)
    if act == 'ssh_key_del':
        if not re.fullmatch(r'SHA256:[A-Za-z0-9+/]{43}', arg): return (['sh', '-c', 'echo "Ungültiger Fingerabdruck"; exit 1'], 10)
        return ([sys.executable, __file__, '--key-del', arg], 30)
    if act == 'ssh_password':
        if arg not in ('on', 'off'): return (['sh', '-c', 'exit 1'], 5)
        return ([sys.executable, __file__, '--ssh-password', arg], 60)
    if act == 'f2b_unban':
        if not IPRE.match(arg): return (['sh', '-c', 'echo "Ungültige IP"; exit 1'], 5)
        return (['fail2ban-client', 'unban', arg], 30)
    if act == 'logs':
        if arg not in SERVICES: return (['sh', '-c', 'echo "Unbekannter Dienst"; exit 1'], 5)
        if arg == 'apache2': return (['tail', '-n', '80', '/var/log/apache2/ghostnode-error.log'], 20)
        return (['journalctl', '-u', unit(arg), '-n', '80', '--no-pager', '-o', 'short-iso'], 30)
    if act in ('pel_local_login', 'mstdn_local_login'):   # eigene Anmeldung ein-/ausblenden: „an“ = Name+Passwort zeigen (= SSO-Automatik aus)
        if arg not in ('an', 'aus'): return (['sh', '-c', 'echo "Ungültige Angabe (an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'pelican' if act == 'pel_local_login' else 'mastodon', 'sso', 'aus' if arg == 'an' else 'an'], 180)
    if act == 'mail_server':   # 9.7: öffentlicher Mailserver an/aus (ghostnode mail an|aus) – nur diese zwei Werte
        if arg not in ('an', 'aus'): return (['sh', '-c', 'echo "Ungültige Angabe (an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'mail', arg, '--yes'], 900)
    if act in ('fw_open', 'fw_close', 'fw_pelican'):   # 9.8: Firewall – nur streng geprüfte Ports/Quellen, Argumente einzeln (keine Shell)
        a = fw_args(act, arg)
        if a is None: return (['sh', '-c', 'echo "Ungültige Firewall-Angabe"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'firewall'] + a + ['--yes'], 300)
    if act in ('cloud_test', 'cloud_upload'):   # 💾 Backup: ein eingerichtetes Ziel testen / neuestes verschlüsseltes Backup hochladen
        if not cloud_name_known(arg): return (['sh', '-c', 'echo "Unbekanntes Cloud-Ziel"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'test' if act == 'cloud_test' else 'jetzt', arg], 900 if act == 'cloud_test' else 7200)
    if act == 'cloud_toggle':   # „NAME an|aus“ – Einrichten (Zugang) bleibt im Terminal
        p = arg.split(' ')
        if len(p) != 2 or p[1] not in ('an', 'aus') or not cloud_name_known(p[0]): return (['sh', '-c', 'echo "Ungültige Angabe (NAME an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', p[1], p[0]], 300)
    if act == 'cloud_add':   # „NAME sftp host=… user=… [port=…] dir=… keep=… [bw=…]“ | „NAME s3 endpoint=… [region=…] dir=… keep=… [bw=…] [lock=…]“ (+ Umschlag)
        p = arg.split(' ')
        if len(p) < 4 or not cloud_name_free(p[0]) or p[1] not in ('sftp', 's3'): return (['sh', '-c', 'echo "Ungültige Angabe (neues Ziel)"; exit 1'], 5)
        allowed, need = (('host', 'user', 'port', 'dir', 'keep', 'bw'), ('host', 'user', 'dir', 'keep')) if p[1] == 'sftp' else (('endpoint', 'region', 'dir', 'keep', 'bw', 'lock'), ('endpoint', 'dir', 'keep'))
        o = cloud_kv(p[2:], allowed)
        if o is None or any(k not in o for k in need): return (['sh', '-c', 'echo "Ungültige Angabe (neues Ziel)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'neu', p[0], '--typ=' + p[1]] + cloud_flags(o) + (['--zugang-stdin'] if p[1] == 's3' else []) + ['--yes'], 900)
    if act == 'cloud_edit':   # „NAME [dir=…] [keep=…] [bw=…] [lock=…] [an=0|1]“ – nur vorhandene Ziele
        p = arg.split(' ')
        o = cloud_kv(p[1:], ('dir', 'keep', 'bw', 'lock', 'an')) if len(p) >= 2 and cloud_name_known(p[0]) else None
        if not o: return (['sh', '-c', 'echo "Ungültige Angabe (Ziel ändern)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'aendern', p[0]] + cloud_flags(o) + ['--yes'], 300)
    if act == 'cloud_remove':   # „NAME“ oder „NAME zugang“ (Zugang + eigener SSH-Schlüssel löschen) – Backups in der Cloud bleiben
        p = arg.split(' ')
        if len(p) not in (1, 2) or not cloud_name_known(p[0]) or (len(p) == 2 and p[1] != 'zugang'): return (['sh', '-c', 'echo "Ungültige Angabe (Ziel entfernen)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'entfernen', p[0], '--yes'] + (['--zugang-loeschen'] if len(p) == 2 else []), 300)
    if act == 'cloud_list':   # Backups im Ziel auflisten (nur Namen/Größen/Zeiten → status.json)
        if not cloud_name_known(arg): return (['sh', '-c', 'echo "Unbekanntes Cloud-Ziel"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'liste', arg], 600)
    if act == 'cloud_wipe':   # alle Ziele aus + ALLE Zugänge löschen (rclone.conf, eigene SSH-Schlüssel) – nur mit „alle“
        if arg != 'alle': return (['sh', '-c', 'echo "Ungültige Angabe"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'cloud', 'aus', '--zugang-loeschen', '--yes'], 300)
    if act == 'backup_plan':   # „tage=N zeit=HH:MM“ (eins oder beides)
        o = {}
        for tkn in arg.split(' '):
            k, sep, v = tkn.partition('=')
            if not sep or k in o or k not in ('tage', 'zeit'): return (['sh', '-c', 'echo "Ungültige Angabe (tage=N zeit=HH:MM)"; exit 1'], 5)
            o[k] = v
        if not o or ('tage' in o and not (re.fullmatch(r'[1-9][0-9]{0,2}', o['tage']) and 3 <= int(o['tage']) <= 365)) \
                or ('zeit' in o and not re.fullmatch(r'([01][0-9]|2[0-3]):[0-5][0-9]', o['zeit'])):
            return (['sh', '-c', 'echo "Ungültige Angabe (tage=3–365, zeit=HH:MM)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'backup', 'einstellen'] + ['--%s=%s' % (k, o[k]) for k in sorted(o)], 120)
    if act == 'speicher_test':   # 🗄 Zusatzspeicher: Verbindung prüfen (schreibt nur eine kleine Testdatei auf die Box)
        if arg != '': return (['sh', '-c', 'echo "Ungültige Angabe"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'speicher', 'test'], 300)
    if act == 'speicher_bereich':   # 🗄 „NAME an|aus“ oder „alle an|aus“ – nur RootAdmins; läuft im Hintergrund (systemd-run), Stand in status.json
        p = arg.split(' ')
        if len(p) != 2 or p[1] not in ('an', 'aus') or p[0] not in ('fdroid', 'mastodon-medien', 'pelican-backups', 'alle'):
            return (['sh', '-c', 'echo "Ungültige Angabe (NAME an|aus)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'speicher', 'bereich', p[1], p[0], '--ja', '--hintergrund'], 300)
    if act in ('tempo_status', 'mstdn_status'):   # 🔌 nur lesen (Claude „Server-Aktionen“): ghostnode tempo status | mastodon status
        if arg != '': return (['sh', '-c', 'echo "Ungültige Angabe"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'tempo', 'status'] if act == 'tempo_status' else ['bash', ROOT_SCRIPT, 'mastodon', 'status'], 120)
    if act == 'mstdn_quelle':   # 🔌 ghostnode mastodon quelle status|original|ghostnode – Umschalten nur RootAdmins (su_only), mit Freigabe-Geräten nur mit Freigabe
        if arg not in ('status', 'original', 'ghostnode'): return (['sh', '-c', 'echo "Ungültige Angabe (status|original|ghostnode)"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'mastodon', 'quelle', arg], 120 if arg == 'status' else 7200)   # Fork bauen dauert
    if act == 'update_dienst':   # ⬆️ ghostnode update <dienst> --yes: nur ein Name aus UPD_DIENSTE (fest, kleingeschrieben), nie ein anderes Argument
        if arg not in UPD_DIENSTE: return (['sh', '-c', 'echo "Unbekannter Dienst"; exit 1'], 5)
        return (['bash', ROOT_SCRIPT, 'update', arg, '--yes'], 3600)
    if act == 'apt_upgrade': return (['sh', '-c', 'export DEBIAN_FRONTEND=noninteractive; apt-get update -q && apt-get -y -q -o Dpkg::Options::=--force-confold upgrade'], 1800)
    if act == 'reboot': return (['shutdown', '-r', '+1', 'GhostNode: Neustart aus dem Admin-Panel'], 30)
    return None
def key_add(line):
    os.makedirs('/root/.ssh', mode=0o700, exist_ok=True)
    have = open(AK).read() if os.path.exists(AK) else ''
    if line.split()[1] in have: print('Schlüssel ist schon eingetragen.'); return 0
    with open(AK, 'a') as f: f.write(('' if not have or have.endswith('\n') else '\n') + line + '\n')
    os.chmod(AK, 0o600); print('✔ SSH-Schlüssel hinzugefügt.'); return 0
def key_del(fp):
    if not os.path.exists(AK): print('Keine Schlüssel.'); return 1
    keep, gone = [], 0
    for l in open(AK).read().splitlines():
        tmp = S + '/.k'; open(tmp, 'w').write(l + '\n'); rc, o = sh(['ssh-keygen', '-lf', tmp], 10); os.unlink(tmp)
        if rc == 0 and fp in o.split(): gone += 1; continue
        keep.append(l)
    if not gone: print('Schlüssel nicht gefunden.'); return 1
    if not [l for l in keep if KEYRE.match(l.strip())] and sshd_opt('passwordauthentication') == 'no':
        print('Abgelehnt: das ist der letzte Schlüssel und Passwort-Login ist aus – du würdest dich aussperren.'); return 1
    open(AK, 'w').write('\n'.join(keep) + ('\n' if keep else '')); print('✔ SSH-Schlüssel entfernt.'); return 0
def ssh_password(mode):
    if mode == 'off' and not [k for k in keys()]:
        print('Abgelehnt: erst einen SSH-Schlüssel hinterlegen – sonst sperrst du dich aus.'); return 1
    d = '/etc/ssh/sshd_config.d'; os.makedirs(d, exist_ok=True); f = d + '/10-ghostnode.conf'
    open(f, 'w').write('# erzeugt von ghostnode-agent (Admin → Server)\nPasswordAuthentication %s\nKbdInteractiveAuthentication no\n' % ('yes' if mode == 'on' else 'no'))
    rc, o = sh(['sshd', '-t'], 10)
    if rc: os.unlink(f); print('sshd-Konfiguration fehlerhaft – zurückgenommen: ' + o[-300:]); return 1
    unitn = 'ssh' if os.path.exists('/lib/systemd/system/ssh.service') else 'sshd'
    sh(['systemctl', 'reload', unitn], 20)
    print('✔ Passwort-Login per SSH ist jetzt ' + ('an' if mode == 'on' else 'aus (nur noch mit Schlüssel)') + '.'); return 0
# RootAdmin → Admin im Gameserver-Panel / in Mastodon (über die GhostNode-Anmeldung): alle SSO_SYNC_EVERY Sekunden im Hintergrund
# „ghostnode sso admin-sync“ starten (nur, wenn eines der beiden eingerichtet ist; ein Lauf zur Zeit – Sperre im Root-Script).
SSO_SYNC_EVERY = 600; SSO_SYNC_MARK = S + '/.sso-admin-sync'
def sso_admin_tick(now=None):
    now = time.time() if now is None else now
    if not (os.path.exists('/etc/ghostnode/pelican.conf') or os.path.exists('/etc/ghostnode/mastodon.conf')): return False
    try:
        if now - os.path.getmtime(SSO_SYNC_MARK) < SSO_SYNC_EVERY: return False
    except FileNotFoundError: pass
    open(SSO_SYNC_MARK, 'w').close(); os.utime(SSO_SYNC_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'sso', 'admin-sync'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: Panel-Grenzen je Rolle (Block „gn-pellimits“): jede Minute „ghostnode pelican grenzen auto“ – das Root-Script fragt die Webseite
# und bootet das Panel nur, wenn sich der Soll-Stand geändert hat (Hash) oder der letzte volle Abgleich zu alt ist.
PLIM_EVERY = 55; PLIM_MARK = S + '/.pellimits-tick'
def plim_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/pelican.conf'): return False
    try:
        if now - os.path.getmtime(PLIM_MARK) < PLIM_EVERY: return False
    except FileNotFoundError: pass
    open(PLIM_MARK, 'w').close(); os.utime(PLIM_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'pelican', 'grenzen', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# Dokumente (Block „gn-docs“): einmal pro Stunde „ghostnode docs supporter auto“ – Supporter-Speicher (Rolle „Supporter“ + eingetragener CryptPad-Schlüssel)
# mit den CryptPad-Regeln abgleichen; das Root-Script schreibt nur bei Änderung und startet CryptPad dann neu.
DOCSUP_EVERY = 3600; DOCSUP_MARK = S + '/.docs-supporter-tick'
def docsup_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/docs.conf'): return False
    try:
        if now - os.path.getmtime(DOCSUP_MARK) < DOCSUP_EVERY: return False
    except FileNotFoundError: pass
    open(DOCSUP_MARK, 'w').close(); os.utime(DOCSUP_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'docs', 'supporter', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: Mastodon (Block „gn-mastodon“): jede Minute „ghostnode mastodon auto“ – Rollen (Hash, spätestens alle 5 Minuten), Löschfristen gesperrter
# Konten, IFTAS-Sperrliste (höchstens alle 24 h). Das Root-Script prüft selbst, ob es etwas zu tun gibt.
MSR_EVERY = 55; MSR_MARK = S + '/.mastodon-tick'
# 🔄 Updates (Block „gn-versionen“): einmal am Tag „ghostnode versionen pruefen --leise“ – NUR prüfen (Quellen lesen, Zwischenspeicher
# schreiben, Sicherheitsupdates ins Ereignis-Log). Aktualisieren geht ausschließlich von Hand im Terminal (ghostnode versionen update …).
VER_EVERY = 86400; VER_MARK = S + '/.versionen-tick'; VER_JSON = S + '/versionen.json'
VER_TOOL_IDS = ('mastodon', 'mailcow', 'pelican-panel', 'pelican-wings', 'composer', 'phpmyadmin', 'roundcube', 'rclone', 'ntfy')
def ver_tick(now=None):
    now = time.time() if now is None else now
    try:
        if now - os.path.getmtime(VER_MARK) < VER_EVERY: return False
    except FileNotFoundError: pass
    open(VER_MARK, 'w').close(); os.utime(VER_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'versionen', 'pruefen', '--leise'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
def ver_info():
    # → {'available_updates': [...], 'versions_checked': ts} aus dem Zwischenspeicher des Root-Scripts (nur bekannte Felder, geprüft)
    j = json.load(open(VER_JSON))
    items = []
    for t in j.get('tools', [])[:20]:
        if not isinstance(t, dict) or t.get('tool') not in VER_TOOL_IDS or t.get('update') is not True: continue
        v = {k: str(t.get(k, ''))[:40] for k in ('tool', 'installed', 'pinned', 'newest')}
        if not all(re.fullmatch(r'[A-Za-z0-9._-]{0,40}', x) for x in v.values()): continue
        v['security'] = t.get('security') if t.get('security') in ('ja', 'nein', 'unbekannt') else 'unbekannt'
        v['major'] = t.get('major') is True; v['present'] = t.get('present') is True
        items.append(v)
    return {'available_updates': items, 'versions_checked': int(j.get('checked', 0))}
def msr_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/mastodon.conf'): return False
    try:
        if now - os.path.getmtime(MSR_MARK) < MSR_EVERY: return False
    except FileNotFoundError: pass
    open(MSR_MARK, 'w').close(); os.utime(MSR_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'mastodon', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: Profilbilder (Block „gn-avatar“): jede Minute „ghostnode avatare auto“ – das Root-Script fragt die Webseite und gleicht nur ab,
# wenn sich die Liste geändert hat (Hash) oder der letzte volle Abgleich älter als 10 Minuten ist (Änderungen direkt in Mastodon).
AVS_EVERY = 55; AVS_MARK = S + '/.avatar-tick'
def avs_tick(now=None):
    now = time.time() if now is None else now
    if not (os.path.exists('/etc/ghostnode/pelican.conf') or os.path.exists('/etc/ghostnode/mastodon.conf')): return False
    try:
        if now - os.path.getmtime(AVS_MARK) < AVS_EVERY: return False
    except FileNotFoundError: pass
    open(AVS_MARK, 'w').close(); os.utime(AVS_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'avatare', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# 9.6: GhostNode-Bann (Block „gn-bann“): jede Minute „ghostnode bann auto“ – holt fällige Mastodon-Aufträge der Webseite (nur mit Mastodon)
BANN_EVERY = 55; BANN_MARK = S + '/.bann-tick'
def bann_tick(now=None):
    now = time.time() if now is None else now
    if not os.path.exists('/etc/ghostnode/mastodon.conf'): return False
    try:
        if now - os.path.getmtime(BANN_MARK) < BANN_EVERY: return False
    except FileNotFoundError: pass
    open(BANN_MARK, 'w').close(); os.utime(BANN_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'bann', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
# Kontolöschung in den Diensten (Block „gn-kontodienste“): jede Minute „ghostnode konto-dienste auto“ – holt fällige Lösch-Aufträge der Webseite
KDL_EVERY = 55; KDL_MARK = S + '/.konto-dienste-tick'
def kdl_tick(now=None):
    now = time.time() if now is None else now
    try:
        if now - os.path.getmtime(KDL_MARK) < KDL_EVERY: return False
    except FileNotFoundError: pass
    open(KDL_MARK, 'w').close(); os.utime(KDL_MARK, (now, now))
    subprocess.Popen(['bash', ROOT_SCRIPT, 'konto-dienste', 'auto'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
    return True
def requests():
    lock = open('/run/ghostnode-agent.lock', 'w')
    try: fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError: return   # ein Auftrag läuft noch
    gid = grp.getgrnam(APP_GROUP).gr_gid
    upd_offers = [0]   # ⬆️ Angebote der Update-Freigabe in diesem Lauf (git fetch je Angebot)
    def _mtime(x):   # Datei kann zwischen glob und lstat verschwinden (Web-Benutzer räumt auf) – nie den ganzen Lauf abbrechen
        try: return os.lstat(x).st_mtime
        except OSError: return 0
    for f in sorted(glob.glob(REQ + '/*.json'), key=_mtime):
        # 9.4: nur echte, kleine Dateien (keine Links), Felder streng geprüft
        try:
            fd = os.open(f, os.O_RDONLY | os.O_NOFOLLOW | getattr(os, 'O_NONBLOCK', 0)); st = os.fstat(fd)
            raw = os.read(fd, 8192) if stat.S_ISREG(st.st_mode) and st.st_size <= 8192 else b''; os.close(fd)
            r = json.loads(raw.decode('utf-8')) if raw else None
        except Exception: r = None
        if isinstance(r, dict) and r.get('action') == 'update_commit' and upd_offers[0] >= UPD_OFFERS_PER_RUN: continue   # ⬆️ L-E: höchstens 2 Angebote je Lauf, Rest wartet
        try: os.unlink(f)
        except Exception: pass
        if not isinstance(r, dict): continue
        rid, act, by, arg, otp = str(r.get('id', '')), str(r.get('action', '')), str(r.get('by', ''))[:60], str(r.get('arg', ''))[:1200], str(r.get('otp', ''))[:6]
        seal = r.get('seal') if act == 'cloud_add' else None   # verschlüsselter S3-Zugang – nie in results/ oder ins Protokoll
        try: ts = float(r.get('ts', 0))
        except Exception: ts = 0
        if not re.fullmatch(r'[0-9a-f]{16}', rid) or not re.fullmatch(r'[a-z0-9_]{2,20}(:[a-z0-9-]{2,40})?', act) or abs(time.time() - ts) > 900: continue
        by = re.sub(r'[^\w .@-]', '?', by)
        if act == 'update_commit': upd_offers[0] += 1; upd_offer(r, rid, arg, by, gid); continue   # ⬆️ nur Angebot auf der Freigabe-Seite – ausgeführt wird erst nach geprüftem Passkey (upd_answers)
        special = dns_action(act, arg) or special_action(act, arg)   # 🌐 DNS: eigener Abschnitt (dns_action), sonst die übrigen Aufträge
        if special is not None: cmd, t = special
        elif act.startswith('restart:') and act[8:] in SERVICES: cmd, t = ['systemctl', 'restart', unit(act[8:])] if os.path.isdir('/run/systemd/system') else ['service', unit(act[8:]), 'restart'], 120
        elif act in ACTIONS: cmd, t = ACTIONS[act]
        else: log('abgelehnt (unbekannt) %s von %s' % (act, by)); continue
        res = RES + '/' + rid + '.json'
        appr = r.get('approval') if 'approval' in r else None   # 🔐 Freigabe aus der Admin-App (prüft job_allowed/approval_check selbst)
        via = r.get('via')   # 🔌 „claude“: Auftrag aus dem Claude-Konnektor → nur feste Liste, ändernde nur mit Geräte-Freigabe (gn-claude-agent)
        rs_ok, rs_why = root_script_ok() if ROOT_SCRIPT in cmd else (True, '')   # S2: unsicheres Root-Script → ablehnen, bevor Code/Freigabe verbraucht wird
        if via is not None: ok, why, fgnote = (False, 'Root-Script: ' + rs_why, '') if not rs_ok else claude_job_allowed(act, arg, by, appr, rid) if via == 'claude' else (False, 'Unbekannte Herkunft des Auftrags.', '')
        else: ok, why, fgnote = job_allowed(act, arg, by, otp, appr, rid) if rs_ok else (False, 'Root-Script: ' + rs_why, '')   # RootAdmin frei (kritisch ggf. mit Freigabe), sonst Freigabe oder Server-Code
        if fgnote: log('Freigabe ok %s von %s: %s' % (act, by, fgnote))
        if not ok:
            log('abgelehnt %s von %s: %s' % (act, by, why))
            d = {'id': rid, 'action': act, 'arg': ('' if act == 'ssh_key_add' else arg[:100]), 'by': by, 'started': int(time.time()), 'finished': int(time.time()), 'rc': 1, 'state': 'abgelehnt', 'out': why}
            with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
            os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
            continue
        inp = None
        if '--zugang-stdin' in cmd:
            inp = seal_open(seal, rid, arg.split(' ')[0])
            if inp is None:
                log('abgelehnt %s von %s: Zugangsdaten nicht lesbar' % (act, by))
                d = {'id': rid, 'action': act, 'arg': arg[:100], 'by': by, 'started': int(time.time()), 'finished': int(time.time()), 'rc': 1, 'state': 'abgelehnt',
                     'out': 'Zugangsdaten nicht lesbar (Umschlag fehlt, abgelaufen oder gehört nicht zu diesem Auftrag) – bitte erneut eingeben.'}
                with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
                os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
                continue
        seal = None
        if act == 'nc_tool': cmd = nct_env(cmd, by, fgnote)   # ☁️ Herkunft + geprüftes RootAdmin-Merkmal (gn-nctool-agent)
        log('ausgeführt %s von %s' % (act, by))
        def write(d):
            with open(res + '.tmp', 'w') as fh: json.dump(d, fh)
            os.chmod(res + '.tmp', 0o640); os.chown(res + '.tmp', 0, gid); os.replace(res + '.tmp', res)
        d = {'id': rid, 'action': act, 'arg': ' '.join(arg.split()[2:])[:100] if act == 'ssh_key_add' else arg[:100], 'by': by, 'started': int(time.time()), 'state': 'läuft'}
        if fgnote: d['approval'] = fgnote[:200]
        if via == 'claude': d['via'] = 'claude'
        write(d)
        # S1: läuft gerade ein anderer ghostnode-Lauf (z. B. Update), wartet der Auftrag bis zur halben Zeit auf die globale Sperre statt sofort zu scheitern
        os.environ['GN_LOCK_WAIT'] = str(max(30, t // 2))
        try: rc, o = sh(['env', 'GN_ECHO=1', '/usr/local/sbin/ghostnode-run', 'web-' + act.replace(':', '-')] + cmd, t, inp)
        finally: os.environ.pop('GN_LOCK_WAIT', None)   # Hintergrund-Läufe (Ticks) sollen bei Sperre weiter still überspringen
        inp = None
        log('fertig %s rc=%s' % (act, rc))
        o = SECRET_MASK.sub(r'\1\2\3\4•••', re.sub(r'\x1b\[[0-9;]*m', '', o))   # nie Passwörter/Schlüssel in results/ (für die Webseite lesbar)
        if act == 'nc_tool': o = nct_mask(o)   # ☁️ auch Freigabe-Links (/s/<Token>)
        d.update({'finished': int(time.time()), 'rc': rc, 'state': 'ok' if rc == 0 else 'Fehler', 'out': '\n'.join(o.splitlines()[-60:])}); write(d)
    try: upd_answers(gid); upd_sweep()   # ⬆️ Antworten der Freigabe-Seite prüfen (unter derselben Sperre wie die Aufträge), Abgelaufenes wegräumen
    except Exception as e: log('update-freigabe: ' + repr(e)[:200])
    for f in glob.glob(RES + '/*.json'):
        if time.time() - os.path.getmtime(f) > 7 * 86400: os.unlink(f)
if __name__ == '__main__':
    if len(sys.argv) == 3 and sys.argv[1] == '--key-add': sys.exit(key_add(sys.argv[2]))
    if len(sys.argv) == 3 and sys.argv[1] == '--key-del': sys.exit(key_del(sys.argv[2]))
    if len(sys.argv) == 3 and sys.argv[1] == '--ssh-password': sys.exit(ssh_password(sys.argv[2]))
    if len(sys.argv) >= 2 and sys.argv[1].startswith('--upk-reg-'): sys.exit(upk_cli(sys.argv[1:]))   # ⬆️ nur „ghostnode freigabe passkey neu“ (root, Terminal)
    try: status()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + repr(e) + '\n')
    rs_ok, rs_why = root_script_ok()
    if not rs_ok:   # S2: keine Hintergrund-Läufe mit unsicherem Root-Script; Aufträge damit lehnt requests() mit Grund ab (sichtbar im Admin-Panel)
        log('Root-Script unsicher – Hintergrund-Läufe und Aufträge damit gesperrt: ' + rs_why)
        open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'root-script: ' + rs_why + '\n')
        requests(); sys.exit(1)
    try: sso_admin_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'sso: ' + repr(e) + '\n')
    try: fw_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'fw: ' + repr(e) + '\n')
    try: plim_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'pellimits: ' + repr(e) + '\n')
    try: avs_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'avatare: ' + repr(e) + '\n')
    try: bann_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'bann: ' + repr(e) + '\n')
    try: kdl_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'konto-dienste: ' + repr(e) + '\n')
    try: msr_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'mastodon: ' + repr(e) + '\n')
    try: docsup_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'docs-supporter: ' + repr(e) + '\n')
    try: ver_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'versionen: ' + repr(e) + '\n')
    try: dns_tick()
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'dns: ' + repr(e) + '\n')
    try: upd_panic_tick()   # ⬆️ Not-Aus der Webseite gesehen → Update-Sperre (nur root hebt sie auf)
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'update-sperre: ' + repr(e) + '\n')
    requests()
    try: upd_tick()   # ⬆️ nach den Aufträgen: „git fetch“ (bis 90 s) hält keinen Auftrag auf
    except Exception as e: open(S + '/agent-error.log', 'a').write(time.strftime('%F %T ') + 'update-info: ' + repr(e) + '\n')
