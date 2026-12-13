<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 🖥 Server → „☁️ Nextcloud → Werkzeuge“: die wichtigen occ-Aufgaben als feste, geprüfte Aktionen – nie ein freies occ-Eingabefeld.
 * Weg: Formular (CSRF über guard_post, Recht system.manage) → admin_nct_post baut „NAME [WERT …]“ → sv_request('nc_tool', …) (RootAdmin bzw.
 * Server-Code, Step-up, Audit) → Root-Agent prüft dieselbe Liste noch einmal (Block „gn-nctool-agent“: nct_action) → „ghostnode nextcloud werkzeug
 * NAME WERT…“ (Root-Script: nc_tool_cmd prüft ein drittes Mal und gibt die Werte einzeln an occ). Ausgabe kommt gekürzt und geschwärzt zurück.
 * Rechte (Art je Form, z. B. „appstore status“ = lesen):
 *   lesen    status, Prüfung, Apps, Konten, Gruppen, Hintergrundjobs, externer Speicher, 2FA-Stand → system.manage (+ RootAdmin oder Server-Code)
 *   ändern   Wartungsmodus, Datenbank-Reparaturen, Scan, Aufräumen, App-Store/-Updates, Konto an/aus, E-Mail, Quota, Gruppen → zusätzlich IMMER
 *            Passwort + 2FA (Step-up, 5 Minuten), nie aus der Admin-App, nicht bei Not-Aus (Wartung der Webseite sperrt nicht – Lead, 2026-12-09)
 *   Gefahr   Papierkorb/Versionen leeren, 2FA abschalten → zusätzlich eingetippte Bestätigung
 *   nur RootAdmins: 2FA abschalten, in Gruppen aufnehmen, Protokoll lesen, Scan/Papierkorb/Versionen ALLER Konten; dazu Konten der Besitzerin, der
 *            RootAdmin und der Systemrolle (Nextcloud-Kennung = GhostNode-Konto-Nummer) sowie der Notfall-Admin. Das Root-Script schützt zusätzlich
 *            alle Konten der Nextcloud-Gruppe admin (echte Gruppenliste per occ user:info; Merkmal GN_NCT_SU setzt nur der Agent).
 * Bekannte Grenze: Step-up (Passwort + 2FA) und die eingetippte Bestätigung prüft nur die Webseite – der Agent kennt keine Sitzung. Er prüft
 *            selbst RootAdmin-Liste, Server-Code/Freigabe und dieselbe Werkzeug-Liste; das Root-Script die Werte und geschützten Konten.
 * Nie: Passwörter (Anmeldung über GhostNode, Notzugang /login?direct=1), Konten anlegen/löschen, Apps installieren, Gruppe „admin“.
 * Eigene Umsetzung für GhostNode (occ-Befehle nach docs.nextcloud.com, Admin-Handbuch „Using the occ command“ – nur gelesen).
 */
const SV_NCT_ACTIONS = ['nc_tool'];
/** Aktion des Bereichs → Recht (admin.php: $perm_for + guard_post mit CSRF) */
const NCT_ADMIN_ACTIONS = ['nct_do' => 'system.manage'];
/**
 * Werkzeuge: Name → Formen [Art, Prüfer der Werte]. Art: lesen | aendern | gefahr (je Form, z. B. „appstore status“ liest nur). Prüfer: uid, group,
 * mail, quota, page (1–999), lines (1–50), min (5–480), =wort (genau dieses Wort). Gleiche Liste: NCT_TOOLS im Agent, nc_tool_cmd im Root-Script.
 */
const NCT_TOOLS = [
    'status' => [['lesen', []]], 'pruefen' => [['lesen', []]], 'apps' => [['lesen', []]], 'app_updates' => [['lesen', []]], 'gruppen' => [['lesen', []]],
    'jobs' => [['lesen', []]], 'extern' => [['lesen', []]], 'benutzer' => [['lesen', []], ['lesen', ['page']]], 'benutzer_info' => [['lesen', ['uid']]],
    'log' => [['lesen', []], ['lesen', ['lines']]], 'zweifaktor_status' => [['lesen', ['uid']]], 'hintergrund' => [['lesen', []]],
    'appstore' => [['lesen', ['=status']], ['aendern', ['=an|aus']], ['aendern', ['=an', 'min']]],
    'wartung' => [['aendern', ['=an|aus']]], 'db' => [['aendern', []]], 'reparieren' => [['aendern', []], ['aendern', ['=teuer']]], 'scan' => [['aendern', ['uid']]],
    'aufraeumen' => [['aendern', []]], 'app_update' => [['aendern', []]], 'mimetype' => [['aendern', []]],
    'aktivieren' => [['aendern', ['uid']]], 'deaktivieren' => [['aendern', ['uid']]], 'email' => [['aendern', ['uid', 'mail']]], 'quota' => [['aendern', ['uid', 'quota']]],
    'gruppe_rein' => [['aendern', ['uid', 'group']]], 'gruppe_raus' => [['aendern', ['uid', 'group']]],
    'papierkorb' => [['gefahr', ['uid']]], 'versionen' => [['gefahr', ['uid']]], 'zweifaktor_aus' => [['gefahr', ['uid']]],
];
const NCT_ADMIN_NAME = 'notfall-admin';   // Notfall-Admin in Nextcloud (NC_ADMIN_NAME im Root-Script) – Nextcloud vergleicht Kennungen ohne Groß-/Kleinschreibung
/** Konto-Aufgaben (Ziel = ein Konto) – geschützte Konten nur für RootAdmin */
const NCT_ACCOUNT_TOOLS = ['aktivieren', 'deaktivieren', 'email', 'quota', 'gruppe_rein', 'gruppe_raus', 'zweifaktor_aus', 'papierkorb', 'versionen'];   // gleiche Liste wie nc_tool_guard im Root-Script
/**
 * Auswahl in den Karten: Wert im Formular → [Karte, Beschriftung, Werkzeug, Felder]. Felder: uid, mail, quota, group, page, lines, min oder =wort.
 * Lange Läufe (*) laufen auf dem Server im Hintergrund – Stand in der Karte „Ergebnis“.
 */
const NCT_FORM = [
    'status' => ['lesen', 'Status (Version, Wartung)', 'status', []],
    'pruefen' => ['lesen', 'Sicherheits- & Einrichtungsprüfung', 'pruefen', []],
    'apps' => ['lesen', 'Apps (aktiv/aus)', 'apps', []],
    'app_updates' => ['lesen', 'App-Updates verfügbar? (nur bei offenem App-Store)', 'app_updates', []],
    'appstore_status' => ['lesen', 'App-Store-Fenster: Stand', 'appstore', ['=status']],
    'benutzer' => ['lesen', 'Konten auflisten (50 je Seite)', 'benutzer', ['page']],
    'benutzer_info' => ['lesen', 'Konto: Speicher, letzte Anmeldung, Gruppen', 'benutzer_info', ['uid']],
    'gruppen' => ['lesen', 'Gruppen', 'gruppen', []],
    'log' => ['lesen', 'Protokoll: letzte Einträge (nur RootAdmins)', 'log', ['lines']],
    'jobs' => ['lesen', 'Hintergrundjobs (Auszug)', 'jobs', []],
    'extern' => ['lesen', 'Externer Speicher (ohne Zugangsdaten)', 'extern', []],
    'zweifaktor_status' => ['lesen', 'Konto: 2FA-Stand', 'zweifaktor_status', ['uid']],
    'hintergrund' => ['lesen', 'Hintergrund-Lauf: Stand', 'hintergrund', []],
    'wartung_an' => ['wartung', 'Wartungsmodus an (Nextcloud für alle gesperrt)', 'wartung', ['=an']],
    'wartung_aus' => ['wartung', 'Wartungsmodus aus', 'wartung', ['=aus']],
    'db' => ['wartung', 'Datenbank: fehlende Indizes/Spalten/Schlüssel', 'db', []],
    'reparieren' => ['wartung', 'Reparatur (maintenance:repair)', 'reparieren', []],
    'reparieren_teuer' => ['wartung', 'Reparatur inkl. aufwendiger Schritte *', 'reparieren', ['=teuer']],
    'scan' => ['wartung', 'Dateien neu einlesen – ein Konto', 'scan', ['uid']],
    'scan_alle' => ['wartung', 'Dateien neu einlesen – alle Konten * (nur RootAdmins)', 'scan', ['=alle']],
    'aufraeumen' => ['wartung', 'Dateicache aufräumen (files:cleanup)', 'aufraeumen', []],
    'papierkorb' => ['wartung', 'Papierkorb leeren – ein Konto', 'papierkorb', ['uid']],
    'papierkorb_alle' => ['wartung', 'Papierkorb leeren – ALLE Konten * (nur RootAdmins)', 'papierkorb', ['=alle']],
    'versionen' => ['wartung', 'Alte Versionen löschen – ein Konto', 'versionen', ['uid']],
    'versionen_alle' => ['wartung', 'Alte Versionen löschen – ALLE Konten * (nur RootAdmins)', 'versionen', ['=alle']],
    'appstore_an' => ['wartung', 'App-Store-Fenster öffnen (schließt sich selbst)', 'appstore', ['=an', 'min']],
    'appstore_aus' => ['wartung', 'App-Store-Fenster schließen', 'appstore', ['=aus']],
    'app_update' => ['wartung', 'Store-Apps aktualisieren (nur bei offenem App-Store)', 'app_update', []],
    'mimetype' => ['wartung', 'Dateitypen-Liste aktualisieren', 'mimetype', []],
    'aktivieren' => ['benutzer', 'Konto aktivieren', 'aktivieren', ['uid']],
    'deaktivieren' => ['benutzer', 'Konto deaktivieren', 'deaktivieren', ['uid']],
    'email' => ['benutzer', 'E-Mail-Adresse setzen', 'email', ['uid', 'mail']],
    'quota' => ['benutzer', 'Speicher-Quota setzen', 'quota', ['uid', 'quota']],
    'gruppe_rein' => ['benutzer', 'Zu Gruppe hinzufügen (nur RootAdmins)', 'gruppe_rein', ['uid', 'group']],
    'gruppe_raus' => ['benutzer', 'Aus Gruppe entfernen', 'gruppe_raus', ['uid', 'group']],
    'zweifaktor_aus' => ['benutzer', '2FA des Kontos abschalten (nur RootAdmins)', 'zweifaktor_aus', ['uid']],
];
const NCT_CARDS = ['lesen' => ['🔎 Ansehen', 'Anzeigen'], 'wartung' => ['🛠 Wartung', 'Ausführen'], 'benutzer' => ['👤 Konten', 'Übernehmen']];
const NCT_OUT_MAX = 4000;   // Zeichen je Ergebnis in der Karte (der Agent liefert höchstens 60 Zeilen, das Root-Script höchstens 58 à 300 Zeichen)

/** ein Wert gegen seinen Prüfer (nur ASCII, keine führenden „-“, keine Pfade, keine Leerzeichen) */
function nct_val_ok(string $kind, string $v): bool {
    if ($kind !== '' && $kind[0] === '=') return in_array($v, explode('|', substr($kind, 1)), true);
    switch ($kind) {
        case 'uid': return (bool)preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}$/D', $v) && (strtolower($v) !== 'alle' || $v === 'alle');   // „ALLE“/„Alle“ nie
        case 'group': return (bool)preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.@-]{0,63}$/D', $v) && strtolower($v) !== 'admin';
        case 'mail': return strlen($v) <= 254 && !str_contains($v, '..')
            && (bool)preg_match('/^[A-Za-z0-9_%+](?:[A-Za-z0-9._%+-]{0,62}[A-Za-z0-9_%+-])?@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D', $v);
        case 'quota': return (bool)preg_match('/^(none|default|[1-9][0-9]{0,4}(MB|GB|TB))$/D', $v);
        case 'page': return (bool)preg_match('/^[1-9][0-9]{0,2}$/D', $v);
        case 'lines': return (bool)preg_match('/^[1-9][0-9]?$/D', $v) && (int)$v <= 50;
        case 'min': return (bool)preg_match('/^[1-9][0-9]{0,2}$/D', $v) && (int)$v >= 5 && (int)$v <= 480;
    }
    return false;
}
/** „NAME [WERT …]“ → [Name, Werte, Art] oder null (unbekannt/ungültig) */
function nct_parse(string $arg): ?array {
    if ($arg === '' || strlen($arg) > 400 || $arg !== trim($arg) || str_contains($arg, '  ') || preg_match('/[^\x21-\x7e ]/', $arg)) return null;
    $p = explode(' ', $arg); $name = array_shift($p);
    if (!isset(NCT_TOOLS[$name])) return null;
    foreach (NCT_TOOLS[$name] as [$kind, $form]) {
        if (count($form) !== count($p)) continue;
        $ok = true;
        foreach ($form as $i => $k) if (!nct_val_ok($k, $p[$i])) { $ok = false; break; }
        if (!$ok) continue;
        if ($name === 'deaktivieren' && strtolower($p[0]) === NCT_ADMIN_NAME) return null;   // Notfall-Admin nie (auch NOTFALL-ADMIN)
        return [$name, $p, $kind];
    }
    return null;
}
function nct_arg_ok(string $arg): bool { return nct_parse($arg) !== null; }
/** lesen | aendern | gefahr (unbekannt → gefahr) */
function nct_kind(string $arg): string { $p = nct_parse($arg); return $p ? $p[2] : 'gefahr'; }
/** nur RootAdmins (gleich: nct_su_only im Agent) – 2FA abschalten, in Gruppen aufnehmen, Protokoll, Scan/Papierkorb/Versionen ALLER Konten */
function nct_superuser_only(string $arg): bool {
    $p = nct_parse($arg);
    if (!$p) return true;
    return in_array($p[0], ['zweifaktor_aus', 'gruppe_rein', 'log'], true) || (in_array($p[0], ['papierkorb', 'versionen', 'scan'], true) && $p[1] === ['alle']);
}
/**
 * Geschütztes Ziel-Konto für Nicht-RootAdmin? Notfall-Admin (jede Schreibweise) und – über die Kennung = GhostNode-Konto-Nummer (OIDC „sub“) –
 * Konten der RootAdmin und der Systemrolle (Besitzerin/Administratoren). Admins in Nextcloud prüft zusätzlich das Root-Script.
 */
function nct_protected_target(string $arg): bool {
    $p = nct_parse($arg);
    if (!$p || !in_array($p[0], NCT_ACCOUNT_TOOLS, true) || $p[1][0] === 'alle') return false;
    $uid = $p[1][0];
    if (strtolower($uid) === NCT_ADMIN_NAME) return true;
    if (!preg_match('/^[1-9][0-9]{0,11}$/D', $uid)) return false;
    try { $u = user_load((int)$uid); } catch (Throwable $e) { return true; }   // unklar → geschützt
    if (!$u) return false;
    return !empty($u['role_is_system']) || roles_is_owner($u) || sv_is_superuser(['username' => (string)$u['username']]);   // N2: Besitzerin immer
}
/** N1: Konto-Werkzeug auf EIN Konto – ein RootAdmin bestätigt es bei eingetragenen Freigabe-Geräten auf dem Gerät (nur dann reicht der Agent
 *  das RootAdmin-Merkmal weiter; die Webseite kennt die Nextcloud-Gruppe admin nicht vorab). */
function nct_needs_fg_su(string $arg): bool {
    $p = nct_parse($arg);
    return $p !== null && in_array($p[0], NCT_ACCOUNT_TOOLS, true) && ($p[1][0] ?? '') !== 'alle';
}
/** Not-Aus → Grund (ändernde Werkzeuge pausieren), sonst ''. Die Wartung der Webseite sperrt nicht (Lead, 2026-12-09: Arbeiten an Nextcloud gerade dann). */
function nct_paused(): string {
    return setting('discord_nsfw_off', '') === '1' ? 'Not-Aus ist an – ändernde Nextcloud-Werkzeuge sind gesperrt (Ansehen geht weiter).' : '';
}
/**
 * Zusatzregeln für „nc_tool“ in sv_request/fg_request (nach Recht, RootAdmin-Liste und Argument): geschützte Konten nur RootAdmins ($me);
 * Ändern immer mit Passwort + 2FA (Step-up), nie aus der Admin-App ($as), nicht bei Not-Aus. Fehler: InvalidArgumentException.
 */
function nct_request_check(string $arg, ?array $as = null, ?array $me = null): void {
    if (nct_kind($arg) === 'lesen') return;
    $me = $me ?? $as ?? current_user();
    if (nct_protected_target($arg) && !sv_is_superuser($me)) throw new InvalidArgumentException('Dieses Konto ist geschützt (Notfall-Admin, Besitzerin, RootAdmin oder Administrator) – das dürfen nur RootAdmins ändern.');
    if ($as !== null) throw new InvalidArgumentException('Ändernde Nextcloud-Werkzeuge gehen nur in der Zentrale (mit Passwort + 2FA).');
    if (($why = nct_paused()) !== '') throw new InvalidArgumentException($why);
    if (!sv_stepup_ok()) throw new InvalidArgumentException('Bitte zuerst in „☁️ Nextcloud → Werkzeuge“ mit Passwort und 2FA bestätigen (gilt 5 Minuten) – nötig für ändernde Werkzeuge.');
}

/** Formular → „NAME [WERT …]“ (alle Werte geprüft) */
function nct_form_arg(array $in): string {
    $f = NCT_FORM[(string)($in['tool'] ?? '')] ?? null;
    if (!$f) throw new InvalidArgumentException('Unbekanntes Werkzeug.');
    $vals = [];
    foreach ($f[3] as $k) {
        if ($k[0] === '=') { $vals[] = substr($k, 1); continue; }
        if ($k === 'quota') {
            $unit = (string)($in['einheit'] ?? '');
            if ($unit === 'none' || $unit === 'default') $v = $unit;
            elseif (in_array($unit, ['MB', 'GB', 'TB'], true) && preg_match('/^[1-9][0-9]{0,4}$/D', trim((string)($in['menge'] ?? '')))) $v = trim((string)$in['menge']) . $unit;
            else throw new InvalidArgumentException('Quota: Zahl 1–99999 mit MB/GB/TB, „unbegrenzt“ oder „Standard“.');
        } else {
            $raw = (string)($in[$k] ?? '');
            $v = trim($raw);
            if ($v === '' && $k === 'page') $v = '1';
            if ($v === '' && $k === 'lines') $v = '30';
            if ($v === '' && $k === 'min') $v = '60';
        }
        if ($k === 'uid' && strtolower($v) === 'alle') throw new InvalidArgumentException('Die Kennung „alle“ ist reserviert – für alle Konten die Auswahl „… ALLE Konten“ nehmen.');
        if (!nct_val_ok($k, $v)) throw new InvalidArgumentException([
            'uid' => 'Ungültige Konto-Kennung (Nextcloud-Kennung: Buchstaben, Ziffern, _ . @ - · bei GhostNode-Konten die Konto-Nummer).',
            'group' => 'Ungültige Gruppe (Buchstaben, Ziffern, _ . @ - · nie „admin“).', 'mail' => 'Ungültige E-Mail-Adresse.',
            'page' => 'Seite 1–999.', 'lines' => 'Zeilen 1–50.', 'min' => 'Minuten 5–480.', 'quota' => 'Ungültige Quota.'][$k] ?? 'Ungültige Angabe.');
        $vals[] = $v;
    }
    $arg = implode(' ', array_merge([$f[2]], $vals));
    if (!nct_arg_ok($arg)) throw new InvalidArgumentException('Ungültige Angabe.');
    return $arg;
}
/** POST nct_do: Formular → sv_request('nc_tool', …). Recht + CSRF prüft admin.php (guard_post), RootAdmin/Server-Code/Step-up sv_request, der Agent noch einmal. */
function admin_nct_post(string $act, array $in): string {
    if ($act !== 'nct_do') throw new InvalidArgumentException('Unbekannte Aktion.');
    $me = current_user();
    if (!$me || !empty($me['preview']) || !in_array('system.manage', (array)($me['permissions'] ?? []), true)) throw new InvalidArgumentException('Nextcloud-Werkzeuge brauchen das Recht „System“ (system.manage).');
    try { $arg = nct_form_arg($in); }
    catch (InvalidArgumentException $e) { audit('Nextcloud-Werkzeug abgelehnt', mb_substr((string)($in['tool'] ?? ''), 0, 40) . ': ' . mb_substr($e->getMessage(), 0, 120), 'security'); throw $e; }
    $kind = nct_kind($arg);
    if ($kind === 'gefahr') {   // eingetippte Bestätigung: die Konto-Kennung bzw. ALLE
        $p = nct_parse($arg); $want = $p[1] === ['alle'] ? 'ALLE' : $p[1][0];
        if (trim((string)($in['bestaetigung'] ?? '')) !== $want) throw new InvalidArgumentException('Zum Bestätigen „' . $want . '“ eintippen – das lässt sich nicht rückgängig machen.');
    }
    $msg = sv_request('nc_tool', $arg, (string)($in['otp'] ?? ''));
    if ($kind !== 'lesen') audit('Nextcloud-Werkzeug', $arg, 'security');
    return $msg;
}

/** Hintergrund-Lauf aus status.json → nextcloud.job (nur geprüfte Felder) oder null */
function nct_job(?array $d): ?array {
    $j = is_array($d['job'] ?? null) ? $d['job'] : null;
    if (!$j || !in_array($j['state'] ?? '', ['läuft', 'ok', 'Fehler', 'abgebrochen'], true)) return null;
    return ['state' => $j['state'], 'msg' => mb_substr((string)($j['msg'] ?? ''), 0, 200), 'time' => is_int($j['time'] ?? null) ? $j['time'] : 0, 'out' => mb_substr((string)($j['out'] ?? ''), -NCT_OUT_MAX)];
}
/** Ausgabe für die Karte: höchstens NCT_OUT_MAX Zeichen (Ende behalten), escaped */
function nct_pre(string $out): string {
    $o = mb_strlen($out) > NCT_OUT_MAX ? '… ' . mb_substr($out, -NCT_OUT_MAX) : $out;
    return '<pre class="sv-log nct-pre" tabindex="0">' . e($o) . '</pre>';
}

/** Felder einer Karte: alle, die eine ihrer Auswahlen braucht (JS blendet die nicht nötigen aus; ohne JS bleiben alle sichtbar) */
function nct_fields(string $card, string $id, bool $code): string {
    $need = [];
    foreach (NCT_FORM as $f) if ($f[0] === $card) foreach ($f[3] as $k) if ($k[0] !== '=') $need[$k] = true;
    $h = '';
    $fld = fn(string $k, string $label, string $input) => '<label class="nct-f" data-nct-f="' . $k . '"><span>' . e($label) . '</span>' . $input . '</label>';
    if (isset($need['uid'])) $h .= $fld('uid', 'Konto-Kennung (Nextcloud)', '<input name="uid" maxlength="64" pattern="[A-Za-z0-9_][A-Za-z0-9_.@\-]{0,63}" autocomplete="off" spellcheck="false" placeholder="z. B. 42 oder notfall-admin">');
    if (isset($need['mail'])) $h .= $fld('mail', 'E-Mail-Adresse', '<input type="email" name="mail" maxlength="254" autocomplete="off" placeholder="name@beispiel.de">');
    if (isset($need['quota'])) $h .= $fld('quota', 'Quota', '<span class="nct-q"><input name="menge" inputmode="numeric" pattern="[1-9][0-9]{0,4}" maxlength="5" placeholder="10" aria-label="Menge">'
        . '<select name="einheit" aria-label="Einheit"><option value="GB">GB</option><option value="MB">MB</option><option value="TB">TB</option><option value="none">unbegrenzt</option><option value="default">Standard</option></select></span>');
    if (isset($need['group'])) $h .= $fld('group', 'Gruppe (nie „admin“)', '<input name="group" maxlength="64" pattern="[A-Za-z0-9_][A-Za-z0-9_.@\-]{0,63}" autocomplete="off" spellcheck="false">');
    if (isset($need['page'])) $h .= $fld('page', 'Seite', '<input name="page" type="number" min="1" max="999" value="1">');
    if (isset($need['lines'])) $h .= $fld('lines', 'Zeilen', '<input name="lines" type="number" min="1" max="50" value="30">');
    if (isset($need['min'])) $h .= $fld('min', 'Minuten offen', '<input name="min" type="number" min="5" max="480" value="60">');
    if ($card !== 'lesen') $h .= $fld('confirm', 'Bestätigung (nur Papierkorb/Versionen/2FA: Kennung bzw. ALLE eintippen)', '<input name="bestaetigung" maxlength="64" autocomplete="off" spellcheck="false">');
    if ($code) $h .= $fld('otp', 'Server-Code', '<input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required placeholder="6 Ziffern">');
    return $h;
}
/** eine Karte: Auswahl + Felder + genau eine Hauptaktion */
function nct_card(string $card, bool $can, bool $su, string $paused, bool $code, string $note): string {
    [$title, $btn] = NCT_CARDS[$card];
    $id = 'nct-' . $card;
    $opts = '';
    foreach (NCT_FORM as $k => $f) {
        if ($f[0] !== $card) continue;
        $suonly = in_array($k, ['papierkorb_alle', 'versionen_alle', 'zweifaktor_aus', 'gruppe_rein', 'scan_alle', 'log'], true);
        $need = implode(',', array_filter($f[3], fn($x) => $x[0] !== '='));
        if (in_array($f[2], ['papierkorb', 'versionen', 'zweifaktor_aus'], true)) $need .= ($need !== '' ? ',' : '') . 'confirm';
        $opts .= '<option value="' . e($k) . '" data-nct-need="' . e($need) . '"' . ($suonly && !$su ? ' disabled' : '') . '>' . e($f[1]) . '</option>';
    }
    $off = !$can || ($card !== 'lesen' && $paused !== '');
    $conf = $card === 'lesen' ? '' : ' data-confirm="' . e('Nextcloud-Werkzeug wirklich ausführen? Es verändert Nextcloud auf dem Server.') . '"';
    return '<div class="panel sz-m nct-card nct-' . $card . '"><div class="panel-title"><span>// ' . e($title) . '</span></div>'
        . ($note !== '' ? '<p class="muted small">' . $note . '</p>' : '')
        . ($card !== 'lesen' && $paused !== '' ? '<p class="sv-warn small" role="status">⏸ ' . e($paused) . '</p>' : '')
        . '<form method="POST" class="nct-form" data-nct-form' . $conf . '><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="nct_do">'
        . '<label class="nct-f"><span>Aufgabe</span><select name="tool" id="' . $id . '-tool" required>' . $opts . '</select></label>'
        . nct_fields($card, $id, $code)
        . '<div class="nct-go"><button class="btn btn-sm btn-gold"' . ($off ? ' disabled' : '') . '>' . e($btn) . '</button></div></form></div>';
}
/**
 * Bereich „☁️ Nextcloud → Werkzeuge“ (eigenes 4-Spalten-Raster: vier M-Karten = 2 × 2, schmal 1 Spalte). Nur mit system.manage, nicht in
 * „Ansicht als Rolle“, nur wenn Nextcloud eingerichtet ist. $results: sv_results() (nur „nc_tool“ wird gezeigt).
 */
function sv_nextcloud_tools(?array $d, ?array $u, array $results): string {
    if (!$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) return '';
    if (!$d || empty($d['installed'])) return '';
    $can = function_exists('sv_can_act') && sv_can_act($u);
    $su = function_exists('sv_is_superuser') && sv_is_superuser($u);
    $code = $can && !$su;   // normale Admins: Server-Code je Auftrag
    $paused = nct_paused();
    $step = sv_stepup_ok($u);
    $h = '<section class="nct" id="nc-werkzeuge" aria-labelledby="nct-h"><h2 class="nct-h" id="nct-h">☁️ Nextcloud → Werkzeuge</h2>'
        . '<p class="muted small">Feste occ-Aufgaben – kein freier Befehl. Der Server prüft jede Angabe noch einmal und führt sie innerhalb einer Minute aus; '
        . 'Ergebnisse erscheinen rechts. ' . ($can ? ($su ? '' : 'Für dich je Auftrag mit Server-Code. ') : '<b>Nur Ansicht</b> – Aufträge geben RootAdmin oder Admins mit Server-Code. ')
        . 'Passwörter nie hier: Konten melden sich mit GhostNode an, der Notfall-Admin über <code>/login?direct=1</code>.</p>'
        . '<div class="gna-grid nct-grid">'
        . nct_card('lesen', $can, $su, $paused, $code, '')
        . nct_card('wartung', $can, $su, $paused, $code, 'Ändern braucht immer Passwort + 2FA (rechts, 5 Minuten). * = läuft im Hintergrund. Leeren lässt sich nicht rückgängig machen.')
        . nct_card('benutzer', $can, $su, $paused, $code, 'Kennung = Nextcloud-Konto (GhostNode-Konten: Konto-Nummer). Der Notfall-Admin wird nie deaktiviert, die Gruppe „admin“ nie geändert. Konten ohne Recht cloud.access deaktiviert der Abgleich nach 10 Minuten wieder.');
    $ws = is_int($d['wartung_seit'] ?? null) && $d['wartung_seit'] > 0 ? $d['wartung_seit'] : 0;
    $wvon = ($d['wartung_von'] ?? '') === 'backup' ? 'vom Backup – endet nach dem Datenbank-Dump bzw. beim nächsten Backup' : 'über die Werkzeuge';
    $h .= '<div class="panel sz-m nct-card nct-out"><div class="panel-title"><span>// 📄 Ergebnis</span><span class="' . ($step ? 'sv-ok' : 'sv-warn') . ' small">'
        . ($step ? '● bestätigt bis ' . e(date('H:i', (int)($_SESSION['sv_stepup']['until'] ?? 0))) : '● Ändern gesperrt') . '</span></div>';
    if (!$step && $can) $h .= '<form method="POST" class="nct-step"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_reauth">'
        . '<p class="muted small">Ändernde Werkzeuge: zuerst mit Passwort + 2FA bestätigen (gilt 5 Minuten).</p>'
        . sv_stepup_fields($u) . ' <button class="btn btn-sm btn-gold">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>';
    if ($ws) $h .= '<p class="sv-warn small" role="status">🚧 Nextcloud-Wartung an seit ' . e(date('d.m.Y H:i', $ws)) . ' (' . $wvon . ') – Nextcloud ist für alle gesperrt.</p>';
    $job = nct_job($d);
    if ($job) $h .= '<p class="small"><b class="' . ($job['state'] === 'ok' ? 'sv-ok' : ($job['state'] === 'läuft' ? 'sv-warn' : 'sv-bad')) . '">' . ($job['state'] === 'ok' ? '✔' : ($job['state'] === 'läuft' ? '⏳' : '✖'))
        . ' Hintergrund: ' . e($job['state']) . '</b> · ' . e($job['msg']) . ($job['time'] ? ' · ' . e(date('d.m. H:i', $job['time'])) : '') . '</p>'
        . ($job['out'] !== '' && $job['state'] !== 'läuft' ? nct_pre($job['out']) : '');
    $mine = array_slice(array_values(array_filter($results, fn($r) => ($r['action'] ?? '') === 'nc_tool')), 0, 3);
    if (!$mine && !$job) $h .= '<p class="muted small">Noch keine Werkzeug-Aufträge.</p>';
    foreach ($mine as $i => $r) {
        $st = (string)($r['state'] ?? '');
        $h .= '<details class="nct-res"' . ($i === 0 ? ' open' : '') . '><summary><b class="' . ($st === 'ok' ? 'sv-ok' : ($st === 'läuft' ? 'sv-warn' : 'sv-bad')) . '">' . ($st === 'ok' ? '✔' : ($st === 'läuft' ? '⏳' : '✖')) . '</b> '
            . e(mb_substr((string)($r['arg'] ?? ''), 0, 100)) . ' · ' . e(date('d.m. H:i', (int)($r['started'] ?? 0))) . ' · ' . e(mb_substr((string)($r['by'] ?? ''), 0, 60)) . '</summary>'
            . (($r['out'] ?? '') !== '' ? nct_pre((string)$r['out']) : '') . '</details>';
    }
    $h .= '</div></div></section>';
    return $h . '<script src="assets/js/nct.js?v=' . (int)@filemtime(APP_ROOT . '/assets/js/nct.js') . '"></script>';
}
