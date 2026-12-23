<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🐞 Debug-Rechte (Besitzerin 2026-12-20): debug.panel, debug.perm_explain, debug.preview_any, debug.log_view, debug.mail_preview,
 * debug.cache_clear, debug.flags + der Gast-Debug-Schalter „18+ für Gast“. Gilt für Besitzerin/RootAdmin (haben alles) und Rollen, denen nur
 * RootAdmin/Besitzerin ein Recht gibt (ROLE_ROOT_GRANT_PERMS). Nie für Gäste. Nie Geheimnisse, Umgebungswerte, Passwörter, Tokens, E-Mail-Adressen
 * oder private Daten anderer – alles Ausgegebene läuft durch dbg_mask(). Nur lesen bzw. Vorschau (nichts wird gesendet).
 */
const DEBUG_PERMS = ['debug.panel', 'debug.perm_explain', 'debug.preview_any', 'debug.log_view', 'debug.mail_preview', 'debug.cache_clear', 'debug.flags'];
const DEBUG_ADULT_WARNING = 'Nur zum Testen in deiner eigenen Vorschau. Echte Gäste sehen nie 18+ – eine reine Ja/Nein-Frage ist nach deutschem Jugendmedienschutz (JMStV) keine ausreichende Altersprüfung. Schaltet sich nach 2 Stunden automatisch aus.';

/** Not-Aus der Webseite – direkt aus der Einstellung (die Modul-Funktion ist nicht überall geladen → nie „aus“ raten, Fehler = an) */
function dbg_panic(): bool { try { return setting('discord_nsfw_off', '') === '1'; } catch (Throwable $e) { return true; } }
/** hat $u dieses Debug-Recht? (permissions des Kontos; in „Ansicht als Rolle“ gelten die simulierten Rechte) */
function dbg_can(?array $u, string $perm): bool {
    if (!$u || empty($u['id']) || !in_array($perm, DEBUG_PERMS, true)) return false;
    return in_array($perm, (array)($u['permissions'] ?? []), true);
}
/** Geheimnisse maskieren: E-Mail-Adressen, Bearer-/Basic-Header, key/token/secret/password=…, lange Zufallsfolgen (≥ 24 Zeichen) */
function dbg_mask(string $s): string {
    $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[mail]', $s);
    $s = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/i', '$1 [geheim]', $s);
    $kw = '(?:pass(?:word|wd)?|passwort|pwd|secret|token|api[_-]?key|apikey|key|auth|sid|session|cookie|signature|credential|otp|code)';
    $s = preg_replace('/(' . $kw . '["\']?\s*[=:]\s*)"[^"]*"/i', '$1"[geheim]"', $s);   // Werte in Anführungszeichen (auch mit Leerzeichen)
    $s = preg_replace('/(' . $kw . '["\']?\s*[=:]\s*)\'[^\']*\'/i', '$1\'[geheim]\'', $s);
    $s = preg_replace('/(' . $kw . '["\']?\s*[=:]\s*)(?!["\']\[geheim\])[^\s"\'&,;]+/i', '$1[geheim]', $s);
    $s = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $s);                                   // IPv4 (personenbezogen)
    $s = preg_replace('/(?<![0-9a-z:])(?=[0-9a-f:]*(?:::|[a-f]|(?:[0-9a-f]*:){4}))(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{1,4}(?![0-9a-z:])/i', '[ip]', $s);   // IPv6 (nicht Uhrzeiten)
    $s = preg_replace('/[A-Za-z0-9_\-+=]{24,}/', '[geheim]', $s);   // lange Zufallsfolgen (ohne „/“, damit Dateipfade lesbar bleiben)
    return $s;
}
/** Zeile mit 18+-Bezug? (Dateien/Funktionen wie g18*, chat18, age18acc, alter18, auszeit18, telegram18, strip/stripapi, nsfw*, darkroom, adult*,
 *  ghost18kink …) – lieber zu viel auslassen als zu wenig; „i18n“ zählt nicht */
function dbg_line_is_adult(string $l): bool {
    return (bool)preg_match('/nsfw|darkroom|ghoststrip|strip(?:api)?\.php|adult|kink|[a-hj-z_]18(?![0-9])|(?<![0-9])18\s*\+|18plus|verified ?18/i', $l);
}
/** 📜 letzte $n Zeilen (höchstens 200) des PHP-Fehlerprotokolls, maskiert; Zeilen mit 18+-Bezug werden ausgelassen */
function dbg_log_tail(int $n = 200, ?string $file = null): array {
    $file = $file ?? ((string)ini_get('error_log') !== '' ? (string)ini_get('error_log') : (defined('DATA_DIR') ? DATA_DIR . '/php-error.log' : ''));
    if ($file === '' || !is_file($file) || !is_readable($file)) return [];
    $size = (int)@filesize($file); $fh = @fopen($file, 'rb'); if (!$fh) return [];
    fseek($fh, max(0, $size - 262144)); $raw = (string)stream_get_contents($fh); fclose($fh);
    $lines = array_slice(preg_split('/\r?\n/', rtrim($raw)), -max(1, min(200, $n)));
    $out = [];
    foreach ($lines as $l) {
        if (dbg_line_is_adult($l)) { $out[] = '[Zeile mit 18+-Bezug ausgelassen]'; continue; }
        $out[] = mb_substr(dbg_mask($l), 0, 600);
    }
    return $out;
}
/** Lesen des Protokolls mit Rechte-Prüfung */
function dbg_log_view(array $actor): array {
    if (!dbg_can($actor, 'debug.log_view')) throw new RoleDenied('Dafür fehlt das Recht „Fehlerprotokoll lesen“.');
    return dbg_log_tail(200);
}
/** ✉ Vorschau von Systemmails mit Dummy-Daten – wird NIE gesendet */
function dbg_mail_kinds(): array { return ['register' => 'Registrierung (E-Mail bestätigen)', 'reset' => 'Passwort zurücksetzen', 'team' => 'Team-Postfach (Antwort)']; }
function dbg_mail_preview(array $actor, string $kind): array {
    if (!dbg_can($actor, 'debug.mail_preview')) throw new RoleDenied('Dafür fehlt das Recht „Mail-Vorschau“.');
    $t = [
        'register' => ['Willkommen bei GhostNode – bitte E-Mail bestätigen', "Hallo Beispiel-Person,\n\nbitte bestätige deine E-Mail-Adresse:\nhttps://beispiel.invalid/bestaetigen?code=BEISPIEL\n\nWenn du dich nicht registriert hast, ignoriere diese Nachricht."],
        'reset' => ['Passwort zurücksetzen', "Hallo Beispiel-Person,\n\nüber diesen Link setzt du ein neues Passwort (30 Minuten gültig):\nhttps://beispiel.invalid/reset?code=BEISPIEL"],
        'team' => ['Re: Deine Anfrage', "Hallo Beispiel-Person,\n\nvielen Dank für deine Nachricht. (Beispieltext)\n\nViele Grüße\nDas Team"],
    ][$kind] ?? null;
    if (!$t) throw new InvalidArgumentException('Unbekannte Mail-Vorlage.');
    return ['to' => 'beispiel@beispiel.invalid', 'subject' => $t[0], 'body' => $t[1], 'sent' => false];
}
/** 🧹 eigene Zwischenspeicher leeren (nur DATA_DIR/cache/*.json|*.tmp, opcache) → Anzahl Dateien; $confirm = Bestätigung des Nutzers */
function dbg_cache_clear(array $actor, bool $confirm = false): int {
    if (!dbg_can($actor, 'debug.cache_clear')) throw new RoleDenied('Dafür fehlt das Recht „Zwischenspeicher leeren“.');
    if (!$confirm) throw new InvalidArgumentException('Bitte das Leeren bestätigen.');
    $n = 0; $dir = defined('DATA_DIR') ? DATA_DIR . '/cache' : '';
    foreach (($dir !== '' ? (glob($dir . '/*.{json,tmp}', GLOB_BRACE) ?: []) : []) as $f) if (@unlink($f)) $n++;
    if (function_exists('opcache_reset')) @opcache_reset();
    audit('Debug: Zwischenspeicher geleert', $n . ' Dateien', 'warn', $actor);
    return $n;
}
/** 🚩 wirksame Schalter (nur lesen, keine Geheimnisse) → [[Name, Wert]] */
function dbg_flags(array $actor): array {
    if (!dbg_can($actor, 'debug.flags')) throw new RoleDenied('Dafür fehlt das Recht „Schalter ansehen“.');
    $auto = function_exists('acc_reg_auto_perms') ? acc_reg_auto_perms() : [];
    return [
        ['Wartungsmodus', function_exists('maintenance_window_active') && maintenance_window_active() ? 'an' : 'aus'],
        ['Not-Aus (18+ aus)', dbg_panic() ? 'an' : 'aus'],
        ['Registrierung (wirksam)', (function_exists('acc_reg_mode') ? acc_reg_mode() : '?') . ($auto ? ' – automatisch, weil Gäste Dienste nutzen dürfen: ' . implode(', ', $auto) : '')],
        ['Registrierung (Einstellung)', function_exists('acc_reg_mode_set') ? acc_reg_mode_set() : '?'],
        ['18+ für Gast (Debug)', dbg_panic() ? 'aus (Not-Aus)' : (roles_guest_adult_debug_on() ? 'an (nur Vorschau, bis ' . date('H:i', roles_guest_adult_debug_until()) . ')' : 'aus')],
        ['Debug-Leiste (diese Sitzung)', dbg_panel_on() ? 'an' : 'aus'],
    ];
}
/** 🔍 „Warum erlaubt/verboten?“ für Recht $perm und Konto $u → Text (welche Rolle/Regel/Tor entschied) */
function dbg_perm_explain(array $actor, array $u, string $perm): string {
    if (!dbg_can($actor, 'debug.perm_explain')) throw new RoleDenied('Dafür fehlt das Recht „Warum erlaubt/verboten?“.');
    if (!isset(PERMISSIONS[$perm])) return 'Unbekanntes Recht.';
    $has = in_array($perm, (array)($u['permissions'] ?? []), true);
    $why = [];
    if (roles_is_real_owner($u)) $why[] = 'Besitzerin: alle Rechte';
    elseif (function_exists('roles_is_superuser') && roles_is_superuser($u)) $why[] = 'RootAdmin: alle Rechte';
    foreach ((array)($u['role_ids'] ?? []) as $rid) { $r = role_row((int)$rid); if ($r && in_array($perm, role_permissions((int)$rid, (bool)(int)$r['is_system']), true)) $why[] = 'Rolle „' . $r['name'] . '“ gibt es'; }
    if (empty($u['preview']) && function_exists('uperm_active') && in_array($perm, uperm_active((int)($u['id'] ?? 0)), true)) $why[] = 'einzeln vergeben';
    if (in_array($perm, ROLE_ROOT_GRANT_PERMS, true) && !$why) $why[] = 'nur RootAdmin/Besitzerin vergeben dieses Recht';
    if (in_array($perm, ROLE_NSFW_PERMS, true)) $why[] = 'zusätzlich Tor: Verified 18+, NSFW an, kein Not-Aus';
    return ($has ? 'erlaubt' : 'verboten') . ($why ? ' – ' . implode('; ', $why) : ' – keine Rolle gibt es');
}
/** 🐞 Leiste: nur mit debug.panel UND selbst eingeschaltet (Sitzung, Standard aus) */
function dbg_panel_on(): bool { return !empty($_SESSION['dbg_panel_on']); }
function dbg_panel_set(array $actor, bool $on): string {
    if (!dbg_can($actor, 'debug.panel')) throw new RoleDenied('Dafür fehlt das Recht „Debug-Leiste“.');
    if ($on) $_SESSION['dbg_panel_on'] = 1; else unset($_SESSION['dbg_panel_on']);
    return $on ? 'Debug-Leiste an (bis zum Abmelden).' : 'Debug-Leiste aus.';
}
/** kleine eingeklappte Pille unten links (verdeckt keine anderen festen Leisten), aufklappbar: Renderzeit, DB-Abfragen (MySQL), Rollen, Anzahl Rechte – keine Werte */
function dbg_panel_html(?array $u): string {
    if (!dbg_can($u, 'debug.panel') || !dbg_panel_on()) return '';
    $ms = (int)round((microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000);
    $q = isset($GLOBALS['__dbg_q']) ? (string)(int)$GLOBALS['__dbg_q'] : '–';
    $roles = []; $hid = 0; foreach ((array)($u['role_ids'] ?? []) as $rid) { $r = role_row((int)$rid); if ($r) { if (preg_match('/18|nsfw|🔞|darkroom/i', (string)$r['name'])) $hid++; else $roles[] = $r['name']; } }
    if ($hid) $roles[] = '+' . $hid . ' weitere';   // nie 18+-Namen in der Leiste (Not-Aus/Jugendschutz)
    $st = 'background:#0b121b;color:#e2e8f0;border:1px solid #3a4456;border-radius:12px;font:.75rem/1.4 system-ui,sans-serif';
    return '<details class="dbg-panel" style="position:fixed;left:8px;bottom:8px;z-index:40;max-width:min(92vw,420px);' . $st . '"><summary aria-label="Debug-Leiste öffnen" title="Debug" style="cursor:pointer;min-width:44px;min-height:44px;display:flex;align-items:center;justify-content:center;list-style:none">🐞</summary>'
        . '<div style="padding:8px 12px;max-height:40vh;overflow:auto"><b>Debug</b> · Seite ' . $ms . ' ms · DB-Abfragen ' . htmlspecialchars($q) . ' · Rollen: ' . htmlspecialchars(implode(', ', $roles) ?: '–') . ' · ' . count((array)($u['permissions'] ?? [])) . ' Rechte'
        . '<form method="POST" action="admin.php?tab=debug" style="margin-top:6px">' . (function_exists('csrf_field') ? csrf_field() : '') . '<input type="hidden" name="tab" value="debug"><input type="hidden" name="action" value="dbg_panel"><input type="hidden" name="on" value="0"><button style="min-height:32px;cursor:pointer">Debug-Leiste aus</button></form></div></details>';
}
function dbg_inject(string $buf): string {
    try {
        if (!function_exists('current_user')) return $buf;
        $h = dbg_panel_html(current_user()); if ($h === '') return $buf;
        $bp = strripos($buf, '</body>'); return $bp === false ? $buf : substr($buf, 0, $bp) . $h . substr($buf, $bp);
    } catch (Throwable $e) { return $buf; }
}
/** 🎭 „Ansicht als Rolle“ für jede Rolle: braucht debug.preview_any statt roles.manage – hier die Prüfung */
function dbg_preview_any_ok(?array $u): bool { return dbg_can($u, 'debug.preview_any') && empty($u['preview']); }

// ---------------------------------------------------------------- 🐞 „18+ für Gast (nur Debug)“
const DEBUG_GUEST_ADULT_HOURS = 2;
function roles_guest_adult_debug_until(): int { return (int)setting('debug_guest_adult_until', '0'); }
function roles_guest_adult_debug_on(): bool { return roles_guest_adult_debug_until() > time(); }
/**
 * Schalten dürfen nur Besitzerin/RootAdmin in eigener Sitzung (nie Vorschau). Einschalten nur in zwei Schritten: Warnung lesen + „Verstanden“
 * ($confirm, serverseitig erzwungen, protokolliert); schaltet sich nach 2 h selbst aus; Not-Aus verbietet es. Ausschalten braucht keine Bestätigung.
 */
function roles_guest_adult_debug_set(array $actor, bool $on, bool $confirm = false): string {
    if (!roles_is_owner($actor)) roles_deny($actor, '„18+ für Gast (nur Debug)“', 'Das schaltet nur die Besitzerin bzw. RootAdmin.');
    if ($on) {
        if (dbg_panic()) throw new RoleDenied('Not-Aus ist an – 18+ bleibt aus, auch in der Vorschau.');
        if (!$confirm) throw new InvalidArgumentException('Bitte erst die Warnung lesen und „Verstanden“ ankreuzen.');
        audit('Debug: Warnung „18+ für Gast“ bestätigt', 'Verstanden', 'security', $actor);
    }
    set_setting('debug_guest_adult_until', $on ? (string)(time() + DEBUG_GUEST_ADULT_HOURS * 3600) : '0');
    audit('Debug: 18+ für Gast ' . ($on ? 'an (2 h, nur Vorschau)' : 'aus'), '', 'security', $actor);
    return $on ? 'An für 2 Stunden – wirkt nur in deiner Vorschau.' : 'Aus.';
}
/**
 * Gilt NUR für die eigene Vorschau von Besitzerin/RootAdmin (selbst Verified 18+ – das 18+-Tor dort prüft weiter). Nicht angemeldete Gäste und alle
 * anderen: immer false. Die 18+-Tore (Verified 18+, NSFW an, Not-Aus) ändert der Schalter nicht; Not-Aus sperrt auch diesen Weg.
 * NICHT ANGESCHLOSSEN: Es gibt keine „Ansicht als Gast“ und keine Ja/Nein-Zwischenseite in echten 18+-Zonen; die Funktionen sind nur vorbereitet.
 * Wird sie je angeschlossen: das Ziel (dbg18_target) MUSS als lokaler Pfad geprüft werden (kein „//“, kein Schema, kein Host), sonst offener Weiterleiter.
 */
function roles_guest_adult_debug_for(?array $viewer): bool {
    if ($viewer === null || empty($viewer['id']) || !roles_guest_adult_debug_on()) return false;
    if (dbg_panic()) return false;
    return roles_is_real_owner($viewer) || (function_exists('roles_is_superuser') && roles_is_superuser($viewer));
}
/** „Bist du schon 18?“ in der Gast-Vorschau: Antwort JA/NEIN, sitzungsgebunden, protokolliert → true bei JA */
function roles_guest_adult_debug_answer(array $viewer, bool $yes): bool {
    if (!roles_guest_adult_debug_for($viewer)) return false;
    $_SESSION['dbg_adult_yes'] = $yes ? min(roles_guest_adult_debug_until(), time() + DEBUG_GUEST_ADULT_HOURS * 3600) : 0;
    audit('Debug-Vorschau Gast: „Bist du schon 18?“ → ' . ($yes ? 'JA' : 'NEIN'), '', 'security', $viewer);
    return $yes;
}
/** hat der Betrachter in dieser Sitzung JA gewählt (und läuft der Schalter noch)? */
function roles_guest_adult_debug_passed(?array $viewer): bool {
    return roles_guest_adult_debug_for($viewer) && (int)($_SESSION['dbg_adult_yes'] ?? 0) > time();
}
/** Zwischenseite (Markup): nur wenn der Schalter an ist; sonst leer. Knöpfe ≥ 44 px, ohne Inline-Skript. $target = lokaler Pfad für „JA“ */
function roles_guest_adult_debug_interstitial(?array $viewer, string $target): string {
    if (!roles_guest_adult_debug_for($viewer)) return '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    return '<main class="dbg-18" style="max-width:640px;margin:40px auto;padding:0 16px"><p role="note" style="border:1px solid #f3c262;border-radius:10px;padding:10px 12px">Debug-Vorschau – echte Gäste bekommen diese Frage nie, für sie bleibt 18+ gesperrt (Ja/Nein reicht nach JMStV nicht).</p>'
        . '<h1>Bist du schon 18?</h1><form method="POST" style="display:flex;gap:12px"><input type="hidden" name="dbg18_target" value="' . $h($target) . '">'
        . '<button name="dbg18" value="1" class="btn btn-gold" style="min-height:44px;min-width:120px">JA</button><button name="dbg18" value="0" class="btn" style="min-height:44px;min-width:120px">NEIN</button></form></main>';
}

/**
 * 🔍 „Warum?“-Zeile für Fehlerseiten (403) und den Rollen-Editor: nur für Inhaber von debug.perm_explain, nie bei 18+-Rechten (keine Details zu 18+-Bereichen
 * für Personen, die das 18+-Tor nicht bestehen – sie sehen dort gar nichts). → Text oder ''
 */
function dbg_why_line(?array $u, string $perm): string {
    if (!dbg_can($u, 'debug.perm_explain') || !isset(PERMISSIONS[$perm])) return '';
    if (in_array($perm, ROLE_NSFW_PERMS, true) || roles_guest_hard_stop($perm) && strpos($perm, 'debug.') !== 0) return '';
    try { return 'Warum? Fehlendes Recht „' . (ROLE_PERM_TITLES[$perm] ?? $perm) . '“ (' . $perm . ') – ' . dbg_perm_explain($u, $u, $perm); } catch (Throwable $e) { return ''; }
}
