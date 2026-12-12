<?php
/**
 * Tests für 9.9 Creator: Verifizierung mit Abzeichen und Bewertungen/Erfahrungsberichte (inc/modules/creator99.php) – nur Testdaten.
 *   php tools/tests/creator99_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/creator99_test.php          (gegen ein lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncreator99-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/creator_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage() ?: '!'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema();
cr99_schema();

// ---------- Schema & Rechte ----------
t(!array_diff(['creator_verify', 'gn_reviews'], db_tables($db)) && setting('creator99_schema') === CR99_SCHEMA, 'Migration: Tabellen angelegt (' . $engine . ')');
cr99_schema();
t(isset(PERMISSIONS['creator.verify']) && in_array('creator.verify', role_permissions(1, true), true), 'Recht creator.verify vorhanden, Administratoren haben es');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, "array_fill_keys(CR_VERIFY_ACTIONS, 'creator.verify')") && CR_VERIFY_ACTIONS === ['cr_verify'] && !array_intersect(CR_VERIFY_ACTIONS, CR_ADMIN_ACTIONS)
    && CR_ADMIN_TABS['creator'][2] === ['creator.moderate', 'creator.verify'], 'Admin: Verifizierung läuft über guard_post mit eigenem Recht, nicht über creator.moderate');

// ---------- Konten ----------
$tag = bin2hex(random_bytes(3));
$mkrole = function (string $name, array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rMember = $mkrole('R9Member', []); $rCreator = $mkrole('R9Creator', ['creator.page']); $rMod = $mkrole('R9Mod', ['creator.moderate', 'admin.access']);
$rVer = $mkrole('R9Verify', ['creator.verify', 'admin.access']); $rBoth = $mkrole('R9Both', ['creator.verify', 'creator.moderate', 'admin.access']);
$U = [];
foreach (['ana' => $rCreator, 'ben' => $rCreator, 'cara' => $rMember, 'dan' => $rMember, 'eva' => $rMember, 'mod' => $rMod, 'ver' => $rVer, 'both' => $rBoth] as $k => $r)
    $U[$k] = auth_create('c9' . $k . $tag, 'Test-Passwort-123!', $r, 'C9 ' . ucfirst($k));
$u = fn(string $k) => user_load($U[$k]);
cr_slug_set($U['ana'], 'ana9-' . $tag); cr_slug_set($U['ben'], 'ben9-' . $tag);

// ---------- Verifizierung ----------
t(err(fn() => cv_request($u('cara'), str_repeat('x', 40))) !== '', 'Antrag: Nicht-Creator abgelehnt');
t(err(fn() => cv_request($u('ana'), str_repeat('x', 40))) !== '', 'Antrag: ohne angelegte Creator-Seite abgelehnt');
cr_page_save($U['ana'], ['enabled' => 1, 'headline' => 'Avatare']); cr_page_save($U['ben'], ['enabled' => 1, 'headline' => 'Welten']);
t(err(fn() => cv_request($u('ana'), 'kurz')) !== '', 'Antrag: Begründung zu kurz');
cv_request($u('ana'), "Mein Shop: https://ana.booth.pm\nund ko-fi.com/ana <b>");
t(cv_status($U['ana']) === 'requested' && !cv_badge_on($U['ana']) && cv_badge_html($U['ana']) === '', 'offener Antrag: noch kein Abzeichen');
t(str_contains(err(fn() => cv_request($u('ana'), str_repeat('y', 30))), 'wartet'), 'Antrag: nur einer zugleich');
// Rechte
t(str_contains(err(fn() => cv_decide($u('cara'), $U['ana'], 'approve', '')), 'Recht'), 'Entscheiden ohne Recht verboten');
t(str_contains(err(fn() => cv_decide($u('mod'), $U['ana'], 'approve', '')), 'Recht'), 'creator.moderate allein reicht nicht (getrenntes Recht)');
cv_request($u('ben'), 'Ich bin Ben, Shop: https://ben.gumroad.com und Profil auf Booth');
$db->prepare("INSERT INTO creator_verify (user_id, status, note, requested, updated) VALUES (?, 'requested', 'x', ?, ?)")->execute([$U['both'], time(), time()]);
t(str_contains(err(fn() => cv_decide($u('both'), $U['both'], 'approve', '')), 'Eigene'), 'Eigene Verifizierung entscheidet niemand selbst');
t(str_contains(err(fn() => cv_decide($u('ver'), $U['ana'], 'reject', '')), 'Begründung'), 'Ablehnen braucht eine Begründung');
t(str_contains(err(fn() => cv_decide($u('ver'), $U['ana'], 'bogus', '')), 'Unbekannt'), 'unbekannte Aktion abgelehnt');
$before = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Creator-Verifizierung%'")->fetchColumn();
cv_decide($u('ver'), $U['ana'], 'approve', 'Shops stimmen überein');
t(cv_status($U['ana']) === 'verified' && cv_badge_on($U['ana']) && str_contains(cv_badge_html($U['ana']), 'Verifizierter Creator'), 'Freigabe: Abzeichen sichtbar');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Creator-Verifizierung%'")->fetchColumn() === $before + 1, 'Entscheidung steht im Protokoll');
t(cv_row($U['ana'])['decided_by'] === 'c9ver' . $tag && cv_row($U['ana'])['reason'] === 'Shops stimmen überein', 'wer/wann/Begründung gespeichert');
t(str_contains(err(fn() => cv_decide($u('ver'), $U['ana'], 'approve', '')), 'offene'), 'erneut freigeben nicht möglich');
// Abzeichen hängt am Creator-Status
cr_ban_set($U['ana'], true);
t(!cv_badge_on($U['ana']), 'gesperrter Creator: Abzeichen weg');
cr_ban_set($U['ana'], false);
cr_mod_set('page', $U['ana'], true);
t(!cv_badge_on($U['ana']), 'ausgeblendete Seite: Abzeichen weg');
cr_mod_set('page', $U['ana'], false);
t(cv_badge_on($U['ana']), 'wieder öffentlich: Abzeichen wieder da');
// Entziehen
t(str_contains(err(fn() => cv_decide($u('ver'), $U['ana'], 'revoke', '')), 'Begründung'), 'Entziehen braucht eine Begründung');
cv_decide($u('both'), $U['ana'], 'revoke', 'Shop nicht mehr bei dir');
t(cv_status($U['ana']) === 'revoked' && !cv_badge_on($U['ana']), 'Entzug: Abzeichen weg');
t(str_contains(err(fn() => cv_request($u('ana'), str_repeat('z', 30))), 'entzogen'), 'nach Entzug kein neuer Antrag über die Seite (nur über die Moderation)');
// Ablehnen + Wartezeit
cv_decide($u('ver'), $U['ben'], 'reject', 'Nachweis reicht nicht');
t(cv_status($U['ben']) === 'rejected' && !cv_badge_on($U['ben']), 'Ablehnung: kein Abzeichen');
t(str_contains(err(fn() => cv_request($u('ben'), str_repeat('n', 30))), 'Tagen'), 'nach Ablehnung Wartezeit');
$db->prepare('UPDATE creator_verify SET decided_at = ? WHERE user_id = ?')->execute([time() - CV_COOLDOWN - 5, $U['ben']]);
cv_request($u('ben'), str_repeat('neu ', 10));
t(cv_status($U['ben']) === 'requested' && cv_row($U['ben'])['reason'] === '', 'nach der Wartezeit neuer Antrag (alte Entscheidung zurückgesetzt)');
cv_cancel($u('ben'));
t(cv_status($U['ben']) === '', 'Antrag zurückgezogen');
t(count(cv_list('requested')) === 1 && cv_list('requested')[0]['user_id'] === $U['both'], 'Liste offener Anträge');
// Anzeige im Admin: nur mit Recht
ob_start(); $_SESSION = []; admin_creator_verify_panel(); $html = (string)ob_get_clean();
t(str_contains($html, 'Verifizierung – Anträge') && !str_contains($html, '<script'), 'Admin-Panel rendert, ohne Skript');

// ---------- Bewertungen ----------
$ana = (string)$U['ana'];
t(rvw_target('creator', $ana) !== null && rvw_target('creator', (string)$U['cara']) === null && rvw_target('bogus', '1') === null && rvw_target('creator', '1; DROP') === null, 'Ziel: nur öffentliche Creator-Seiten bzw. Marktplatz-Arten');
t(str_contains(err(fn() => rvw_save($u('ana'), 'creator', $ana, 5, 'Eigener Eintrag soll nicht gehen')), 'Eigene'), 'eigene Creator-Seite nicht bewertbar');
t(err(fn() => rvw_save($u('cara'), 'creator', $ana, 0, '')) !== '' && err(fn() => rvw_save($u('cara'), 'creator', $ana, 6, '')) !== '', 'Sterne nur 1–5');
t(err(fn() => rvw_save($u('cara'), 'creator', $ana, 5, 'zu kurz')) !== '', 'Text: kurz aber nicht leer abgelehnt');
t(err(fn() => rvw_save($u('cara'), 'creator', (string)$U['dan'], 5, '')) !== '', 'Ziel ohne öffentliche Seite abgelehnt');
$r1 = rvw_save($u('cara'), 'creator', $ana, 4, "Sehr gut\u{202E} <script>alert(1)</script>\n\n\n\nGern wieder");
t($r1['stars'] === 4 && !str_contains($r1['body'], "\u{202E}") && substr_count($r1['body'], "\n") <= 2, 'Bericht gespeichert, Steuer-/Richtungszeichen entfernt');
rvw_save($u('dan'), 'creator', $ana, 2, '');
t(rvw_summary('creator', $ana) === [3.0, 2], 'Durchschnitt und Anzahl');
$r1b = rvw_save($u('cara'), 'creator', $ana, 5, 'Nach Änderung noch besser als vorher');
t($r1b['id'] === $r1['id'] && rvw_summary('creator', $ana) === [3.5, 2] && (int)$db->query('SELECT COUNT(*) FROM gn_reviews')->fetchColumn() === 2, 'eine Bewertung je Konto und Eintrag (Änderung statt zweiter)');
t(count(rvw_list('creator', $ana)) === 2 && rvw_list('creator', $ana)[0]['name'] !== '', 'Liste der Berichte');
// Ratenlimit
$made = 0; $blocked = false;
for ($i = 0; $i < RVW_PER_DAY + 2; $i++) {
    $cid = auth_create('c9cr' . $i . $tag, 'Test-Passwort-123!', $rCreator, 'Cr ' . $i);
    cr_slug_set($cid, 'cr9' . $i . '-' . $tag); cr_page_save($cid, ['enabled' => 1]);
    $e = err(fn() => rvw_save($u('eva'), 'creator', (string)$cid, 5, ''));
    if ($e === '') $made++; else { $blocked = str_contains($e, 'genug'); break; }
}
t($made === RVW_PER_DAY && $blocked, 'Tageslimit für neue Bewertungen (' . RVW_PER_DAY . ')');
// Melden und Moderation
t(str_contains(err(fn() => cr_report($u('cara'), 'review', $r1['id'], 'abuse', '')), 'Eigene'), 'eigenen Bericht melden nicht möglich');
cr_report($u('eva'), 'review', $r1['id'], 'abuse', 'Beleidigung');
$rep = cr_reports('open');
t(count($rep) === 1 && $rep[0]['kind'] === 'review' && $rep[0]['owner'] === $U['cara'] && str_contains($rep[0]['preview'], '★'), 'Meldung in der Creator-Warteschlange (creator.moderate)');
cr_report_resolve($rep[0]['id'], 'remove', 'mod');
t(rvw_get($r1['id'])['status'] === 'removed' && rvw_summary('creator', $ana) === [2.0, 1] && count(rvw_list('creator', $ana)) === 1, 'Moderation: Bericht ausgeblendet, Wertung zählt ihn nicht mehr');
t(str_contains(err(fn() => rvw_save($u('cara'), 'creator', $ana, 5, 'Ich schreibe es einfach neu und neu')), 'entfernt') && str_contains(err(fn() => cr_report($u('dan'), 'review', $r1['id'], 'spam', '')), 'nicht gefunden'), 'entfernter Bericht lässt sich nicht neu schreiben und nicht mehr melden');
rvw_delete_own($u('cara'), 'creator', $ana);
t(rvw_get($r1['id']) !== null, 'von der Moderation entfernter Bericht bleibt als Sperre bestehen');
cr_mod_set('review', $r1['id'], false);
t(rvw_get($r1['id'])['status'] === 'visible', 'Moderation: wiederherstellen');
rvw_delete_own($u('cara'), 'creator', $ana);
t(rvw_get($r1['id']) === null && rvw_summary('creator', $ana)[1] === 1, 'eigenen Bericht zurücknehmen');
// gesperrt
cr_ban_set($U['dan'], true);
t(str_contains(err(fn() => rvw_save($u('dan'), 'creator', (string)$U['ben'], 3, '')), 'gesperrt'), 'für den Creator-Bereich gesperrtes Konto kann nicht bewerten');
cr_ban_set($U['dan'], false);
// Seite ausgeblendet → nicht bewertbar
cr_mod_set('page', $U['ben'], true);
t(rvw_target('creator', (string)$U['ben']) === null, 'ausgeblendete Seite: nicht bewertbar');
cr_mod_set('page', $U['ben'], false);
// Marktplatz-Arten: Sterne laufen auch in mkt_ratings
require_once __DIR__ . '/../../inc/modules/market2.php';
mkt_schema();
$widgets = (function () { require_once __DIR__ . '/../../inc/core/widgets.php'; return array_keys(array_filter(widgets_available(), fn($w) => empty($w['error']))); })();
if ($widgets) {
    $w = $widgets[0];
    t(rvw_target('widget', $w) !== null, 'Marktplatz-Eintrag (Widget) ist ein gültiges Ziel');
    rvw_save($u('cara'), 'widget', $w, 5, 'Praktisch und unauffällig im Alltag');
    t(mkt_rating('widget', $w) === [5.0, 1] && rvw_summary('widget', $w) === [5.0, 1], 'Marktplatz: Sterne landen auch in mkt_ratings');
    rvw_delete_own($u('cara'), 'widget', $w);
    t(mkt_rating('widget', $w)[1] === 0, 'Marktplatz: Rücknahme entfernt auch die Marktplatz-Sterne');
}
// ---------- Datenschutz ----------
rvw_save($u('dan'), 'creator', $ana, 5, 'Alles bestens, danke dir sehr');
t(isset(cr_export($U['dan'])['reviews_written'][0]) && cr_export($U['dan'])['reviews_written'][0]['stars'] === 5, 'Datenexport enthält eigene Berichte');
cr_user_deleted($U['dan']);
t((int)$db->query('SELECT COUNT(*) FROM gn_reviews WHERE user_id = ' . $U['dan'])->fetchColumn() === 0, 'Konto gelöscht: eigene Berichte weg');
cr_user_deleted($U['ana']);
t((int)$db->query("SELECT COUNT(*) FROM gn_reviews WHERE kind = 'creator' AND ref = '" . $U['ana'] . "'")->fetchColumn() === 0 && cv_row($U['ana']) === null, 'Konto gelöscht: Berichte über die Seite und Verifizierung weg');

// ---------- Quelltext-Regeln ----------
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/creator99.php') . file_get_contents(__DIR__ . '/../../creator.php');
t(!str_contains($src, 'client_ip') || substr_count($src, 'client_ip()') === 0, 'keine IP-Adressen in Verifizierung/Bewertungen');
t(!preg_match('/<script(?![^>]*\ssrc=)/i', (string)file_get_contents(__DIR__ . '/../../creator.php')), 'creator.php: kein Inline-Skript mehr');
t(is_file(__DIR__ . '/../../assets/js/creator.js') && str_contains((string)file_get_contents(__DIR__ . '/../../assets/js/creator.js'), 'crLb'), 'Lightbox in assets/js/creator.js');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
