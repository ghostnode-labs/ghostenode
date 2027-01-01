<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLabels Webseite (inc/modules/ghostlabels.php, labels.php, labelsync.php, labels-client.json.php, Zentrale, Migration 47):
 * Einwilligung, Abwahl, eigene Abzeichen, Rechte je Rolle, Abgleich nach server/labels/SYNC.md (Test-Vektor), Löschung, Export, Seiten.
 * Nur Attrappen und Beispiel-Domains/-DIDs.
 *   php tools/tests/ghostlabels_test.php     php tools/ci/my.php tools/tests/ghostlabels_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnlbl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.92'; $_SERVER['HTTP_HOST'] = 'site-test.de'; $_SERVER['SCRIPT_NAME'] = '/labels.php';
$VEC = json_decode((string)file_get_contents($root . '/server/labels/test/sync-vector.json'), true);
$ENV = ['GN_LABELS_SYNC_SECRET' => $VEC['secret'], 'GN_LABELS_HOST' => 'labels.beispiel.de', 'GN_LABELS_DID' => 'did:plc:llllllllllllllllllllllll'];
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/admin/ghostlabels_tab.php';
require_once __DIR__ . '/_2fa.php';
require_once __DIR__ . '/_csrf.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/_lbl_fake.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$why = function (callable $f): string { try { $f(); return ''; } catch (InvalidArgumentException $e) { return $e->getMessage() ?: '?'; } };
set_setting('site_url', 'https://site-test.de');
$TABLES = ['lbl_person', 'lbl_badge', 'lbl_badge_def', 'lbl_block', 'lbl_log', 'lbl_state', 'lbl_nonce', 'lbl_rate'];

// ---------- Migration ----------
t(!array_diff($TABLES, db_tables($db)) && SITE_SCHEMA_VERSION >= 47, 'Migration 47 (' . $engine . ')');
$db->exec('PRAGMA user_version = 46'); site_migrate($db);
t((int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION, 'Migration wiederholbar');
foreach ($TABLES as $tb) $db->exec('DROP TABLE ' . $tb);
$db->exec('PRAGMA user_version = 46'); site_migrate($db);
t(!array_diff($TABLES, db_tables($db)), 'Migration ab 46 legt die Tabellen an');

// ---------- ohne Einrichtung ----------
t(lbl_conf() === null && lbl_sync(['REQUEST_METHOD' => 'GET']) === [404, [], ''] && lbl_datenschutz() === null, 'ohne GN_LABELS_*: aus, Abgleich 404');
foreach ([['GN_LABELS_SYNC_SECRET' => 'ab'], ['GN_LABELS_HOST' => 'kein host'], ['GN_LABELS_DID' => 'did:web:x:8443']] as $bad) {
    foreach (array_merge($ENV, $bad) as $k => $v) $_SERVER[$k] = $v;
    t(lbl_conf() === null, 'ungültige Umgebung = aus: ' . array_key_first($bad));
}
foreach ($ENV as $k => $v) $_SERVER[$k] = $v;
t(lbl_conf() !== null && strlen(lbl_conf()['secret']) === 32, 'eingerichtet: 32-Byte-Schlüssel');

// ---------- Konten und Rechte ----------
$PW = 'Test-Passwort-123!';
$mem = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied'");
$owner = auth_create('besitzerin', $PW, 1, 'Besitzerin');
$admin = auth_create('admin2', $PW, 1, 'Admin Zwei');
$anna = auth_create('anna', $PW, $mem, 'Anna');
$rootU = auth_create('wurzel', $PW, $mem, 'Root');
$fla = auth_create('flausch', $PW, $mem, 'Flausch');
file_put_contents(SV_SUPERUSERS_FILE, "wurzel\n");
foreach ([$owner, $admin, $rootU, $fla] as $id) test_2fa_account($id);
$U = fn(int $id) => user_load($id);
$as = function (int $id) use ($U) { test_2fa_session($id); return $U($id); };
$give = function (int $uid, string $p) use ($db) { $db->prepare('INSERT OR REPLACE INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, NULL, ?, ?, NULL)')->execute([$uid, $p, '', time()]); };
$give($fla, 'labels.flausch');

t(!in_array('labels.manage', $U($anna)['permissions'], true) && !in_array('labels.flausch', $U($anna)['permissions'], true), 'Mitglied: keine Rechte');
t(in_array('labels.manage', $U($admin)['permissions'], true) && !in_array('labels.flausch', $U($admin)['permissions'], true), 'Admin-Rolle: moderieren ja, Flauschbande nie von selbst');
t(in_array('labels.flausch', $U($owner)['permissions'], true) && in_array('labels.flausch', roles_single_only(), true), 'Besitzerin hat alles; Flauschbande nur als Einzelrecht');
t(roles_can_grant($U($owner), 'labels.flausch') && !roles_can_grant($as($rootU), 'labels.flausch') && !roles_can_grant($U($admin), 'labels.flausch'), 'Flauschbande-Recht vergibt nur die Besitzerin');
t(isset(PERMISSION_META['labels.manage'], PERMISSION_META['labels.flausch'], ROLE_PERM_TITLES['labels.flausch']) && uperm_needs_2fa('labels.flausch'), 'Rechte registriert, mit 2FA-Pflicht');

$may = fn(int $id, string $val) => lbl_may_grant($as($id), $val);
t($may($owner, 'flauschbande') && $may($owner, 'ghostnode-team'), 'Besitzerin vergibt beides');
t($may($fla, 'flauschbande') && !$may($fla, 'ghostnode-team'), 'Flausch-Recht: nur Flauschbande');
t(!$may($rootU, 'ghostnode-team') && !$may($admin, 'ghostnode-team') && !$may($admin, 'flauschbande') && !$may($anna, 'flauschbande'), 'Team nie für RootAdmin/Admin; Admin und Mitglied ohne Recht');
$preview = role_preview_apply($U($owner), $mem);
t(!lbl_may_grant($preview, 'flauschbande') && !lbl_is_owner($preview) && !lbl_may_manage($preview), '„Ansicht als Rolle“: nichts');

// ---------- eigene Abzeichen ----------
$def = ['val' => 'code-fuchs', 'art' => 'selbst', 'name_de' => 'Code-Fuchs', 'name_en' => 'Code fox', 'text_de' => 'Selbst gewählt, nicht geprüft.', 'text_en' => 'Self-selected, not verified.'];
t(lbl_fassung() === 0 && count(lbl_defs()) === 8, 'ohne eigene: Fassung 0, 8 Grundwerte');
foreach ([$rootU => 'RootAdmin', $admin => 'Admin', $fla => 'Flausch', $anna => 'Mitglied'] as $id => $who)
    t($why(fn() => admin_lbl_post('lbl_def_new', $def, $as($id))) !== '' && (int)$one('SELECT COUNT(*) FROM lbl_badge_def') === 0, 'eigenes Abzeichen nicht für ' . $who);
t($why(fn() => lbl_def_save($preview, $def, true)) !== '', 'auch nicht in „Ansicht als Rolle“');
$o = $as($owner); test_2fa_off();
t($why(fn() => admin_lbl_post('lbl_def_new', $def, $o)) !== '', 'Zentrale nur mit 2FA-Anmeldung');
$o = $as($owner);
t($why(fn() => admin_lbl_post('lbl_def_new', $def, $o)) === '', 'Besitzerin legt an');
$f1 = lbl_fassung();
t($f1 >= time() - 5 && lbl_defs()['code-fuchs']['angelegt'] === $f1, 'Fassung = Zeit der Änderung');
foreach (['ab' => 'zu kurz', 'code2' => 'Ziffern', '-code' => 'Strich vorn', 'Code' => 'groß', 'porn' => 'reserviert', 'verified' => 'reserviert', 'furry' => 'Grundwert', '!hide' => 'Ausrufezeichen', 'sexy-fox' => '18+', 'code-fuchs' => 'doppelt'] as $v => $label)
    t($why(fn() => lbl_def_save($o, ['val' => $v] + $def, true)) !== '', 'Kürzel abgelehnt (' . $label . '): ' . $v);
foreach (['name_de' => 'NSFW Fan', 'name_en' => 'Adult club', 'text_de' => 'Nur ab 18+', 'text_en' => 'Fetish friends', 'name_de ' => '   '] as $k => $v)
    t($why(fn() => lbl_def_save($o, [trim($k) => $v, 'val' => 'test-wert'] + $def, true)) !== '', 'Text abgelehnt: ' . json_encode($v));
t($why(fn() => lbl_def_save($o, ['text_de' => str_repeat('ä', 301), 'val' => 'test-wert'] + $def, true)) !== '' && $why(fn() => lbl_def_save($o, ['art' => 'admin', 'val' => 'test-wert'] + $def, true)) !== '', 'zu lang / unbekannte Art');
foreach (["Pro\u{200B}be" => 'Null-Breite', "Probe\u{202E}xet" => 'Schreibrichtung', "Pro\u{00AD}be" => 'weiches Trennzeichen', "\u{FEFF}" => 'nur unsichtbar', "po\u{200D}rn" => 'Verbinder im Wort'] as $v => $label)
    t($why(fn() => lbl_def_save($o, ['name_de' => $v, 'val' => 'test-wert'] + $def, true)) !== '', 'Text abgelehnt: ' . $label);
t(lbl_adult_word('ｐｏｒｎ') && lbl_adult_word('𝗇𝗌𝖿𝗐') && lbl_def_why(['name_de' => "Technik \u{1F469}\u{200D}\u{1F4BB}", 'zustand' => 'aktiv', 'val' => 'test-wert'] + $def) === '', 'Ersatzschreibweisen erkannt, Emojis mit Verbinder erlaubt');
t(!lbl_adult_word('Essex Sussex Document') && lbl_adult_word('Murrsuits') && lbl_adult_word('18 +') && !lbl_adult_word('118+'), 'Sperrliste: ganze Wörter und Wortanfänge');
lbl_def_save($o, ['name_de' => 'Code-Füchsin', 'art' => 'vergabe', 'zustand' => 'aktiv'] + $def, false);
$d = lbl_defs()['code-fuchs'];
t($d['art'] === 'selbst' && $d['name_de'] === 'Code-Füchsin' && $d['angelegt'] === $f1 && lbl_fassung() > $f1, 'Bearbeiten: Art und „angelegt“ bleiben, Fassung steigt');
set_setting('lbl_fassung', (string)(time() + 1000)); $hi = lbl_fassung();
lbl_def_save($o, ['zustand' => 'aktiv'] + $def, false);
t(lbl_fassung() === $hi + 1, 'Fassung nie kleiner als früher');
t($why(fn() => lbl_def_save($o, ['val' => 'gibt-es-nicht', 'zustand' => 'aktiv'] + $def, false)) !== '', 'Unbekanntes bearbeiten geht nicht');

// ---------- feste Abzeichen bearbeiten ----------
$bd = ['val' => 'furry', 'art' => 'vergabe', 'zustand' => 'aktiv', 'name_de' => 'Furry-Fan', 'name_en' => 'Furry fan', 'text_de' => 'Mag Furrys.', 'text_en' => 'Likes furries.'];
foreach ([$rootU => 'RootAdmin', $admin => 'Admin', $anna => 'Mitglied'] as $id => $who)
    t($why(fn() => admin_lbl_post('lbl_def_save', $bd, $as($id))) !== '' && $why(fn() => admin_lbl_post('lbl_def_reset', $bd, $as($id))) !== '' && lbl_defs()['furry']['name_de'] === 'Furry', 'festes Abzeichen nicht für ' . $who);
$f = lbl_fassung(); $o = $as($owner); $own = count(lbl_own());
t($why(fn() => admin_lbl_post('lbl_def_save', $bd, $o)) === '', 'Besitzerin ändert ein festes Abzeichen');
$d = lbl_defs()['furry'];
t($d['name_de'] === 'Furry-Fan' && $d['art'] === 'selbst' && $d['eigen'] === true && $d['angelegt'] === 1 && lbl_fassung() > $f, 'Name neu, Art bleibt, Fassung steigt');
t(count(lbl_defs()) === 8 + $own && count(lbl_own()) === $own && array_key_first(lbl_defs()) === 'furry', 'zählt nicht als eigenes, Reihenfolge bleibt');
t($why(fn() => lbl_def_save($o, ['name_de' => 'NSFW Fan'] + $bd, false)) !== '' && $why(fn() => lbl_def_save($o, $bd, true)) !== '' && $why(fn() => lbl_def_save($preview, $bd, false)) !== '', '18+-Wörter, Neuanlage und Vorschau abgelehnt');
t($why(fn() => admin_lbl_post('lbl_def_reset', ['val' => 'code-fuchs'], $o)) !== '' && $why(fn() => admin_lbl_post('lbl_def_reset', ['val' => 'furry'], $o)) === '', 'Zurücksetzen nur für feste');
$d = lbl_defs()['furry'];
t($d['name_de'] === 'Furry' && $d['text_en'] === LBL_SELF_EN && $d['eigen'] === false && in_array('furry', array_column(lbl_custom(), 'val'), true), 'Original wieder da, Zeile bleibt für den Dienst');

$bad = [];
foreach (LBL_BASE as $v => $b) {
    if ($why(fn() => lbl_def_save($o, ['val' => $v, 'name_de' => 'Neuer Name'] + $bd, false)) !== '' || lbl_defs()[$v]['name_de'] !== 'Neuer Name' || lbl_defs()[$v]['art'] !== $b[0]) $bad[] = $v;
    if ($why(fn() => lbl_def_reset($o, $v)) !== '' || lbl_defs()[$v]['eigen']) $bad[] = $v . ' zurück';
}
t($bad === [], 'alle 8 festen Abzeichen: ändern und zurücksetzen ' . implode(', ', $bad));
lbl_q("UPDATE lbl_badge_def SET art = 'selbst' WHERE val = 'ghostnode-team'");
t(lbl_defs()['ghostnode-team']['art'] === 'vergabe', 'Art fester Abzeichen kommt immer aus dem Code');
lbl_q("UPDATE lbl_badge_def SET art = 'vergabe' WHERE val = 'ghostnode-team'");

// ---------- Einwilligung, Abwahl ----------
$A = 'did:plc:' . str_repeat('b', 24); $B = 'did:plc:' . str_repeat('c', 24);
$row = fn(string $did, string $val) => lbl_badges($did)[$val] ?? null;
t($why(fn() => lbl_enable($A, 'furry', false)) !== '' && $row($A, 'furry') === null && $one('SELECT COUNT(*) FROM lbl_person') == 0, 'ohne Einwilligung nichts, auch keine Person');
t($why(fn() => lbl_enable($A, 'flauschbande', true)) !== '' && $why(fn() => lbl_enable($A, 'gibt-es-nicht', true)) !== '', 'Vergabe-Abzeichen nicht selbst wählbar');
lbl_enable($A, 'furry', true);
$r = $row($A, 'furry');
t($r['state'] === 'on' && (int)$r['sent_at'] === 0 && (int)$r['seit'] > 0 && $r['consent_version'] === LBL_CONSENT_VERSION && (int)$r['consented_at'] > time() - 5, 'Einwilligung mit Fassung und Zeitpunkt gespeichert');
set_setting('lbl_pause', '1');
t($why(fn() => lbl_enable($A, 'dj', true)) !== '' && lbl_off($A, 'furry', 'self', 'aus') && $row($A, 'furry') === null, 'Pause: nichts Neues, Abwählen geht (nie ausgeliefert: Zeile weg)');
set_setting('lbl_pause', '0');
lbl_enable($A, 'furry', true);
set_setting('maintenance', '1');
t(lbl_paused() && $why(fn() => lbl_enable($A, 'dj', true)) !== '', 'Wartung: nichts Neues');
set_setting('maintenance', '0');
lbl_def_save($o, ['zustand' => 'stillgelegt'] + $def, false);
t(str_contains($why(fn() => lbl_enable($A, 'code-fuchs', true)), 'nicht mehr'), 'stillgelegt: nicht wählbar');
lbl_def_save($o, ['zustand' => 'aktiv'] + $def, false);
$hit = 0; for ($i = 0; $i < 30; $i++) if ($why(fn() => lbl_enable($B, 'dj', true)) === '') { $hit++; lbl_off($B, 'dj', 'self', 'aus'); }
t($hit === LBL_CHANGES_PER_DAY, 'höchstens ' . LBL_CHANGES_PER_DAY . ' Zustimmungen je Konto und Tag');
lbl_q('DELETE FROM lbl_rate');

// ---------- Vergabe: Einladung ----------
$set = function (array $cfg = []) { $GLOBALS['FAKE'] = $cfg; @unlink($GLOBALS['FAKE_FILE']); };
$set(); $F = FK_DID;
t($why(fn() => admin_lbl_post('lbl_invite', ['who' => FK_HANDLE, 'val' => 'ghostnode-team'], $as($rootU))) !== '' && $why(fn() => admin_lbl_post('lbl_invite', ['who' => FK_HANDLE, 'val' => 'furry'], $as($owner))) !== '', 'RootAdmin vergibt kein Team; Selbstwahl wird nie vergeben');
t($why(fn() => admin_lbl_post('lbl_invite', ['who' => FK_HANDLE, 'val' => 'flauschbande'], $as($fla))) === '', 'Flausch-Recht lädt ein');
$r = $row($F, 'flauschbande');
t($r['state'] === 'invited' && (int)$r['sent_at'] === 0 && (int)$r['granted_by'] === $fla && abs((int)$r['invite_expires'] - time() - 30 * 86400) < 10, 'Einladung 30 Tage, noch nichts an');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'labels.eingeladen' AND detail LIKE ?", ['%' . lbl_kurz($F)]) === 1 && (int)$one('SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%' . $F . '%']) === 0, 'Audit mit gekürzter DID');
t($why(fn() => lbl_accept($F, 'flauschbande', false)) !== '' && $row($F, 'flauschbande')['state'] === 'invited', 'Annehmen nur mit Einwilligung');
set_setting('lbl_pause', '1');
t($why(fn() => lbl_accept($F, 'flauschbande', true)) !== '' && $why(fn() => lbl_invite($o, FK_HANDLE, 'ghostnode-team')) !== '', 'Pause: weder annehmen noch einladen');
set_setting('lbl_pause', '0');
t(lbl_off($F, 'flauschbande', 'self', 'abgelehnt') && $row($F, 'flauschbande') === null, 'Ablehnen (nie an): Zeile weg');
lbl_invite($o, FK_HANDLE, 'flauschbande');
lbl_q('UPDATE lbl_badge SET invite_expires = ? WHERE did = ?', [time() - 1, $F]);
t($why(fn() => lbl_accept($F, 'flauschbande', true)) !== '' && !lbl_invites($F), 'abgelaufene Einladung nicht annehmbar');
lbl_cleanup();
t($row($F, 'flauschbande') === null, 'Aufräumen entfernt sie');
lbl_invite($o, FK_HANDLE, 'flauschbande'); lbl_accept($F, 'flauschbande', true);
t($row($F, 'flauschbande')['state'] === 'on' && $why(fn() => lbl_invite($o, FK_HANDLE, 'flauschbande')) !== '', 'angenommen; keine zweite Einladung');
t($why(fn() => admin_lbl_post('lbl_revoke', ['did' => $F, 'val' => 'flauschbande'], $as($anna))) !== '' && $why(fn() => admin_lbl_post('lbl_revoke', ['did' => $A, 'val' => 'furry'], $as($fla))) !== '', 'Entziehen nur mit Recht');
$sent = fn() => lbl_q("UPDATE lbl_badge SET sent_at = 1 WHERE state = 'on'");   // wie nach einem Abgleich
$sent();
admin_lbl_post('lbl_revoke', ['did' => $F, 'val' => 'flauschbande'], $as($fla));
t($row($F, 'flauschbande')['state'] === 'off' && (int)$row($F, 'flauschbande')['sent_at'] > 0, 'entzogen: Zeile „aus“ bleibt');
lbl_invite($o, FK_HANDLE, 'flauschbande'); lbl_q('UPDATE lbl_badge SET invite_expires = 1 WHERE did = ?', [$F]); lbl_cleanup();
t($row($F, 'flauschbande')['state'] === 'off', 'verfallene Neu-Einladung nach „an“: wieder „aus“, nicht weg');
lbl_invite($o, FK_HANDLE, 'ghostnode-team');

// ---------- Sperren, alle zurückziehen ----------
t($why(fn() => admin_lbl_post('lbl_block', ['who' => $A], $as($fla))) !== '' && $why(fn() => admin_lbl_post('lbl_pause', ['on' => '1'], $as($anna))) !== '', 'Sperren/Pause nur labels.manage');
admin_lbl_post('lbl_block', ['who' => $F, 'reason' => 'Test', 'remove' => '1'], $as($admin));
t(lbl_blocked($F) && $row($F, 'ghostnode-team') === null && $why(fn() => lbl_enable($F, 'dj', true)) !== '' && $why(fn() => lbl_invite($o, FK_HANDLE, 'flauschbande')) !== '', 'gesperrt: Einladung weg, nichts Neues');
admin_lbl_post('lbl_unblock', ['did' => $F], $as($admin));
t(!lbl_blocked($F), 'Sperre aufgehoben');
lbl_enable($B, 'artist', true);
t($why(fn() => admin_lbl_post('lbl_revoke_all', ['val' => 'artist'], $as($admin))) !== '', 'alle zurückziehen nur mit Häkchen');
$sent();
admin_lbl_post('lbl_revoke_all', ['val' => 'artist', 'sure' => '1'], $as($admin));
t($row($B, 'artist')['state'] === 'off', 'ganzes Abzeichen zurückgezogen');
lbl_enable($A, 'code-fuchs', true);
admin_lbl_post('lbl_def_save', ['zustand' => 'stillgelegt'] + $def, $as($owner));
t($row($A, 'code-fuchs')['state'] === 'on', 'Stilllegen allein entfernt nichts');
$sent();
admin_lbl_post('lbl_def_save', ['zustand' => 'stillgelegt', 'remove' => '1'] + $def, $as($owner));
t($row($A, 'code-fuchs')['state'] === 'off', 'Stilllegen mit „entfernen“');

// ---------- Abgleich ----------
$sec = hex2bin($VEC['secret']);
$req = function (string $query = '', array $o = []) use ($sec): array {
    $zeit = (string)($o['zeit'] ?? (int)($GLOBALS['__lbl_now'] ?? time())); $nonce = $o['nonce'] ?? bin2hex(random_bytes(16));
    $sig = $o['sig'] ?? hash_hmac('sha256', "GNLS1-REQ\nGET\n/labelsync.php\n$query\n$zeit\n$nonce", $o['key'] ?? $sec);
    return [lbl_sync(['REQUEST_METHOD' => $o['method'] ?? 'GET', 'QUERY_STRING' => $o['sent'] ?? $query, 'HTTP_X_GN_LABELS_ZEIT' => $zeit, 'HTTP_X_GN_LABELS_NONCE' => $nonce, 'HTTP_X_GN_LABELS_SIGNATUR' => $sig]), $nonce];
};
t(hash_hmac('sha256', $VEC['anfrage'], $sec) === $VEC['anfrageSignatur'] && hash_hmac('sha256', "GNLS1-RES\n{$VEC['nonce']}\n" . hash('sha256', $VEC['antwort']), $sec) === $VEC['antwortSignatur'], 'Test-Vektor: Rechenweg');
// Stand aus dem Vektor herstellen
foreach (['lbl_badge', 'lbl_badge_def', 'lbl_nonce'] as $tb) lbl_q('DELETE FROM ' . $tb);
lbl_q('INSERT INTO lbl_badge_def (val, art, zustand, angelegt, name_de, name_en, text_de, text_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', ['code-fuchs', 'selbst', 'aktiv', 1767139200, 'Code-Fuchs', 'Code fox', 'Selbst gewählt, nicht geprüft.', 'Self-selected, not verified.']);
set_setting('lbl_fassung', '1767139200');
foreach ([['furry', 'on', 1767225000123], ['code-fuchs', 'off', 1767225000456]] as [$v, $s, $seit]) lbl_q('INSERT INTO lbl_badge (did, val, state, sent_at, seit) VALUES (?, ?, ?, 1, ?)', [$A, $v, $s, $seit]);
$GLOBALS['__lbl_now'] = (int)$VEC['zeit'];
[[$c, $hd, $body]] = $req('', ['nonce' => $VEC['nonce'], 'sig' => $VEC['anfrageSignatur']]);
$got = json_decode($body, true); $want = json_decode($VEC['antwort'], true);
$sort = fn(array $a) => (usort($a['liste'], fn($x, $y) => [$x['did'], $x['val']] <=> [$y['did'], $y['val']]) ? $a : $a);
t($c === 200 && $sort($got) === $sort($want), 'Test-Vektor: Anfrage angenommen, Antwort inhaltsgleich (Felder und Reihenfolge)');
t(in_array('X-GN-Labels-Signatur: ' . hash_hmac('sha256', "GNLS1-RES\n{$VEC['nonce']}\n" . hash('sha256', $body), $sec), $hd, true), 'Antwort über den gesendeten Körper signiert');
t($req('', ['nonce' => $VEC['nonce']])[0] === [403, [], ''], 'Wiederholung (gleiche Nonce) abgelehnt');
t($req($VEC['anfrageSeite2']['query'], ['sig' => $VEC['anfrageSeite2']['signatur'], 'nonce' => $VEC['nonce']])[0][0] === 403, 'Test-Vektor Seite 2: Nonce schon benutzt');
lbl_q('DELETE FROM lbl_nonce');
t($req($VEC['anfrageSeite2']['query'], ['sig' => $VEC['anfrageSeite2']['signatur'], 'nonce' => $VEC['nonce']])[0][0] === 400, 'Test-Vektor Seite 2: Signatur gültig, Beispiel-Fortsetzung ist kein Paar → 400');
unset($GLOBALS['__lbl_now']);
$now = time();
t($req('', ['zeit' => $now - 301])[0][0] === 403 && $req('', ['zeit' => $now + 302])[0][0] === 403 && $req('', ['zeit' => $now - 290])[0][0] === 200, 'Zeitfenster 300 s');
t($req('', ['key' => random_bytes(32)])[0][0] === 403 && $req('', ['sig' => ''])[0][0] === 403, 'falsche oder fehlende Signatur');
t($req('', ['sent' => 'nach=abc'])[0][0] === 403, 'veränderte Query: Signatur passt nicht');
t($req('', ['method' => 'POST'])[0] === [405, [], ''] && $req('', ['method' => 'HEAD'])[0][0] === 405, 'nur GET');
t($req('', ['nonce' => 'ABCDEF' . str_repeat('0', 26)])[0][0] === 403 && $req('', ['nonce' => 'kurz'])[0][0] === 403, 'Nonce: 32 Hex-Zeichen');
$cnt = (int)$one('SELECT COUNT(*) FROM lbl_nonce'); $req('', ['sig' => str_repeat('0', 64)]);
t((int)$one('SELECT COUNT(*) FROM lbl_nonce') === $cnt, 'Nonce erst nach gültiger Signatur gespeichert');
foreach (['x=1', 'nach=', 'nach=***', 'nach=' . atp_b64('nur-ein-teil'), 'nach=' . atp_b64($A . ' furry') . '&x=1'] as $q) t($req($q)[0] === [400, [], ''], 'ungültige Fortsetzung: ' . substr($q, 0, 30));

// nur Zustimmung: Einladungen und nie-„an“ gehören nicht hinein
foreach (['lbl_badge', 'lbl_nonce'] as $tb) lbl_q('DELETE FROM ' . $tb);
lbl_invite($o, FK_HANDLE, 'flauschbande');
lbl_q("INSERT INTO lbl_badge (did, val, state, sent_at, seit) VALUES (?, 'dj', 'off', 0, 1)", [$A]);
t(json_decode($req()[0][2], true)['liste'] === [], 'Einladung und nie-an nicht in der Liste');
$list = fn() => json_decode($req()[0][2], true)['liste'];
// schnelles An/Aus zwischen zwei Abrufen: nichts bleibt, die DID taucht nie auf
for ($i = 0; $i < 3; $i++) { lbl_enable($A, 'fursuiter', true); lbl_off($A, 'fursuiter', 'self', 'aus'); }
lbl_accept($F, 'flauschbande', true); lbl_off($F, 'flauschbande', 'self', 'aus');
t($list() === [] && $row($A, 'fursuiter') === null && $row($F, 'flauschbande') === null, 'schnelles An/Aus: keine Zeile, nichts veröffentlicht');
lbl_enable($A, 'fursuiter', true); lbl_enable($A, 'convention', true); lbl_forget($A);
t($list() === [] && lbl_badges($A) === [], '„alles entfernen“ vor dem ersten Abgleich: nichts bleibt');
lbl_invite($o, FK_HANDLE, 'flauschbande'); lbl_accept($F, 'flauschbande', true);
$l = $list();
t(count($l) === 1 && $l[0]['soll'] === 'an' && abs($l[0]['seit'] - lbl_ms()) < 60000 && (int)$row($F, 'flauschbande')['sent_at'] > 0, 'ausgeliefertes „an“ wird vermerkt, „seit“ in Millisekunden');
$s1 = $l[0]['seit'];
lbl_off($F, 'flauschbande', 'self', 'aus'); $s2 = $list()[0];
t($s2['soll'] === 'aus' && $s2['seit'] > $s1, 'danach bleibt „aus“, „seit“ größer');
lbl_q('UPDATE lbl_badge SET seit = ? WHERE did = ?', [lbl_ms() + 3600000, $F]); $hi = (int)$row($F, 'flauschbande')['seit'];   // Uhr sprang zurück
lbl_invite($o, FK_HANDLE, 'flauschbande');
t($list() === [['did' => $F, 'val' => 'flauschbande', 'soll' => 'aus', 'seit' => $hi + 1]], 'früher an, neu eingeladen: „aus“; „seit“ steigt auch bei Uhr-Rücksprung');
lbl_accept($F, 'flauschbande', true);
t($list()[0] === ['did' => $F, 'val' => 'flauschbande', 'soll' => 'an', 'seit' => $hi + 2], 'wieder „an“ mit größerem „seit“');
lbl_off($F, 'flauschbande', 'self', 'aus'); lbl_forget($F);
t($list() === [['did' => $F, 'val' => 'flauschbande', 'soll' => 'aus', 'seit' => $hi + 4]], '„alles entfernen“ nach Auslieferung: „aus“ bleibt');

// Seiten
foreach (['lbl_badge', 'lbl_nonce'] as $tb) lbl_q('DELETE FROM ' . $tb);
$db->beginTransaction();
$abc = 'abcdefghijklmnopqrstuvwxyz234567';
for ($i = 0; $i < 401; $i++) { $did = 'did:plc:' . str_repeat('a', 22) . $abc[intdiv($i, 32)] . $abc[$i % 32]; foreach (['furry', 'dj', 'artist'] as $v) lbl_q("INSERT INTO lbl_badge (did, val, state, seit) VALUES (?, ?, 'on', 1)", [$did, $v]); }
$db->commit();
$q = ''; $pages = 0; $seen = []; $tokens = []; $defsOn = []; $fass = [];
do {
    [[$c, , $body]] = $req($q); $j = json_decode($body, true); $pages++;
    if (isset($j['abzeichen'])) $defsOn[] = $pages;
    $fass[$j['fassung']] = true;
    foreach ($j['liste'] as $l) $seen[$l['did'] . ' ' . $l['val']] = true;
    if (!$j['vollstaendig']) { $tokens[] = $j['weiter']; t(count($j['liste']) === LBL_PAGE && preg_match('/^[A-Za-z0-9_-]{1,400}$/D', $j['weiter']) === 1, 'Seite ' . $pages . ': 500 Zeilen und Fortsetzung'); $q = 'nach=' . $j['weiter']; }
    t(strlen($body) <= 256 * 1024, 'Seite ' . $pages . ' unter 256 KiB');
} while (!$j['vollstaendig'] && $pages < 10);
t($pages === 3 && count($seen) === 1203 && count(array_unique($tokens)) === 2 && $defsOn === [1] && count($fass) === 1, 'alle Paare genau einmal; Definitionen nur auf Seite 1');
lbl_q('DELETE FROM lbl_badge');

// ---------- Export, Löschung, Kontolöschung ----------
lbl_enable($A, 'furry', true); lbl_link($A, $anna);
lbl_invite($o, FK_HANDLE, 'ghostnode-team');
$x = lbl_export($A);
t($x['person']['mit_ghostid_verknuepft'] && $x['abzeichen'][0]['einwilligung_fassung'] === LBL_CONSENT_VERSION && $x['protokoll'] !== [], 'Auskunft mit Einwilligung und Protokoll');
t((me_export($U($anna))['ghostlabels'][0]['did'] ?? '') === $A, 'GhostID-Datenexport enthält die Abzeichen');
lbl_q("UPDATE lbl_badge SET sent_at = 1 WHERE did = ? AND val = 'furry'", [$A]);
konto_loeschen($U($anna));
$r = $row($A, 'furry');
t($r['state'] === 'off' && $r['consent_version'] === '' && (int)$r['consented_at'] === 0 && !lbl_row('SELECT 1 AS x FROM lbl_person WHERE did = ?', [$A]) && (int)$one('SELECT COUNT(*) FROM lbl_log WHERE did = ?', [$A]) === 0, 'Kontolöschung: nur (did, val, aus) bleibt');
konto_loeschen($U($fla));
t((int)$one('SELECT COUNT(*) FROM lbl_badge WHERE granted_by = ?', [$fla]) === 0 && (int)$one('SELECT COUNT(*) FROM lbl_log WHERE actor = ?', ['u:' . $fla]) === 0, 'Vergebende Person wird anonymisiert');
lbl_forget($F);
t(!lbl_badges($F) || !array_filter(lbl_badges($F), fn($r) => $r['state'] !== 'off'), '„alles entfernen“: keine Einladung bleibt');

// ---------- Datenbank zurückgespielt: Veröffentlichtes bleibt sichtbar und abwählbar ----------
lbl_q('DELETE FROM lbl_badge'); lbl_q('DELETE FROM lbl_block');
$R = 'did:plc:' . str_repeat('r', 24); $me = $ENV['GN_LABELS_DID'];
$lab = fn(string $val, array $o = []) => $o + ['ver' => 1, 'src' => $me, 'uri' => "at://$R/app.bsky.actor.profile/self", 'val' => $val, 'cts' => '2026-12-31T01:02:03.000Z', 'sig' => ['$bytes' => 'x']];
$url = 'https://labels.beispiel.de/xrpc/com.atproto.label.queryLabels?uriPatterns=' . rawurlencode("at://$R/app.bsky.actor.profile/self") . '&limit=100';
$say = function (array $labels, int $code = 200) use ($set, $url) { $set(['http' => [$url => ['code' => $code, 'headers' => [], 'body' => json_encode(['labels' => $labels, 'cursor' => '5'])]]]); };
$say([$lab('furry'), $lab('dj', ['neg' => true]), $lab('artist', ['src' => 'did:plc:' . str_repeat('x', 24)]), $lab('convention', ['uri' => 'at://' . $B . '/app.bsky.actor.profile/self']), $lab('fursuiter', ['uri' => "at://$R"]), $lab('Sch-Lecht'), 'kaputt', $lab('weg-definiert')]);
t(lbl_nachtragen($R) === 2 && array_keys(lbl_badges($R)) === ['furry', 'weg-definiert'] && !lbl_badges($B) && (int)$row($R, 'furry')['sent_at'] > 0 && (int)$row($R, 'furry')['seit'] > 1e12 && (int)$row($R, 'furry')['consented_at'] === strtotime('2026-12-31T01:02:03Z'), 'nur eigene, noch gültige Labels dieses Kontos werden nachgetragen');
t(lbl_nachtragen($R) === 0, 'zweimal ändert nichts');
lbl_off($R, 'furry', 'self', 'aus');
t($row($R, 'furry')['state'] === 'off', 'danach abwählbar, „aus“ bleibt für den Dienst');
$say([$lab('furry'), $lab('dj')]); lbl_forget($R);
t($row($R, 'furry')['state'] === 'off' && $row($R, 'dj')['state'] === 'off' && (int)$row($R, 'dj')['consented_at'] === 0, '„alles entfernen“ erfasst auch Fehlendes; „aus“ bleibt „aus“');
lbl_q('DELETE FROM lbl_badge');
lbl_enable($R, 'furry', true); lbl_q('UPDATE lbl_badge SET changed_at = ?', [time() - 7200]);
$say([$lab('furry')]); lbl_off($R, 'furry', 'self', 'aus');
t(($row($R, 'furry')['state'] ?? '') === 'off', 'Vermerk „ausgeliefert“ verloren: beim Abwählen nachgefragt, „aus“ bleibt');
lbl_enable($R, 'dj', true); $say([$lab('dj')]); $GLOBALS['FAKE_CALLS'] = []; lbl_off($R, 'dj', 'self', 'aus');
t($row($R, 'dj') === null && $GLOBALS['FAKE_CALLS'] === [], 'schnelles An/Aus: keine Nachfrage, keine Spur');
lbl_enable($R, 'dj', true); lbl_q("UPDATE lbl_badge SET changed_at = ? WHERE val = 'dj'", [time() - 7200]);
foreach ([500, 200] as $code) { $say([], $code); t(lbl_nachtragen($R) === 0, "Labeler antwortet $code ohne Labels: nichts geändert"); }
lbl_off($R, 'dj', 'self', 'aus'); t($row($R, 'dj') === null, 'nie veröffentlicht (Dienst stand): keine Spur');
lbl_q('DELETE FROM lbl_badge'); $say([$lab('artist')]); lbl_block($as($owner), $R, 'Test', true);
t($row($R, 'artist')['state'] === 'off', 'Sperre mit Entziehen erfasst auch Fehlendes');
lbl_q('DELETE FROM lbl_badge'); lbl_q('DELETE FROM lbl_block'); $set();

// ---------- Aufräumen ----------
lbl_q('DELETE FROM lbl_log');
lbl_q("INSERT INTO lbl_log (at, actor, did, val, action) VALUES (?, 'self', ?, 'dj', 'an'), (?, 'self', ?, 'dj', 'aus')", [time() - 366 * 86400, $B, time() - 86400, $B]);
lbl_q('INSERT INTO lbl_nonce (nonce, at) VALUES (?, ?)', [str_repeat('e', 32), time() - 800]);
lbl_cleanup();
t((int)$one('SELECT COUNT(*) FROM lbl_log') === 1 && (int)$one('SELECT COUNT(*) FROM lbl_nonce WHERE nonce = ?', [str_repeat('e', 32)]) === 0, 'Protokoll 12 Monate, Nonces weg');

// ---------- Seiten über HTTP ----------
foreach (['lbl_badge', 'lbl_rate', 'lbl_log', 'lbl_person'] as $tb) lbl_q('DELETE FROM ' . $tb);
lbl_def_save($as($owner), ['val' => 'code-fuchs', 'zustand' => 'aktiv'] + $def, !lbl_row("SELECT val FROM lbl_badge_def WHERE val = 'code-fuchs'"));
$set();
$pages_model = fn() => json_encode(sitenav_model(null));
pages_sync();
require_once $root . '/inc/core/sitenav.php';
t(str_contains($pages_model(), 'labels.php'), 'eingerichtet: Menüpunkt');
foreach ($ENV as $k => $v) unset($_SERVER[$k]);
t(!str_contains($pages_model(), 'labels.php'), 'nicht eingerichtet: kein Menüpunkt');
foreach ($ENV as $k => $v) $_SERVER[$k] = $v;

$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . 'if (!is_file(' . var_export($tmp . '/aus', true) . ')) foreach (' . var_export($ENV, true) . ' as $k => $v) $_SERVER[$k] = $v;'
    . 'chdir(' . var_export($root, true) . '); $p = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . 'if ($p === "/labels-client.json") $p = "/labels-client.json.php";'
    . 'if (str_starts_with($p, "/assets/")) return false;'
    . '$_SERVER["SCRIPT_NAME"] = $p === "/login" ? "/admin.php" : $p;'
    . 'if (in_array($p, ["/labels.php", "/admin.php", "/datenschutz.php", "/feedback.php"], true)) { require_once "inc/core/pages.php"; $GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require_once "inc/modules/atproto_oauth.php"; require "tools/tests/_lbl_fake.php"; }'
    . 'if ($p === "/login") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); test_2fa_login((int)$_GET["as"]); exit("ok"); }'
    . 'if (!in_array($p, ["/labels.php", "/labelsync.php", "/labels-client.json.php", "/admin.php", "/datenschutz.php", "/feedback.php"], true)) { http_response_code(404); exit; }'
    . 'require substr($p, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
/** @return array{0:int,1:array<string,string>,2:string} */
$get = function (string $path, array $o = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $jar = isset($o['jar']) ? $tmp . '/jar-' . $o['jar'] : '';
    $h = array_merge(['Host: ' . ($o['host'] ?? 'site-test.de')], !empty($o['csrf']) ? test_csrf_hdr($jar) : [], $o['headers'] ?? []);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    if (isset($o['post'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['post']));
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $len = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $hd = [];
    foreach (explode("\n", substr($r, 0, $len)) as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $k = strtolower(trim($k)); $hd[$k] = isset($hd[$k]) ? $hd[$k] . ', ' . trim($v) : trim($v); }
    return [$code, $hd, substr($r, $len)];
};
$clean = fn(string $b) => !preg_match('~(Warning|Fatal error|Deprecated|Notice)</b>:~', $b);
$sid = function (string $jar) use ($tmp): string { foreach ((array)@file($tmp . '/jar-' . $jar) as $l) { $p = explode("\t", trim((string)$l)); if (count($p) >= 7 && $p[5] === 'GHOSTNODE') return $p[6]; } return ''; };
session_write_close();

[$c, $h, $b] = $get('/labels-client.json');
$m = json_decode($b, true);
t($c === 200 && str_starts_with($h['content-type'], 'application/json') && !isset($h['set-cookie']) && $m['client_id'] === 'https://site-test.de/labels-client.json' && $m['redirect_uris'] === ['https://site-test.de/labels.php?cb=1']
    && $m['scope'] === 'atproto' && $m['token_endpoint_auth_method'] === 'none' && $m['dpop_bound_access_tokens'] === true && $m['application_type'] === 'web', 'Client-Angaben');
// Regel des Bluesky-Anmeldeservers (atproto, oauth-provider/client-manager.ts): gleicher Ursprung, Pfad von client_uri liegt über client_id
$cu = parse_url($m['client_uri']); $ci = parse_url($m['client_id']);
t($cu['scheme'] . $cu['host'] === $ci['scheme'] . $ci['host'] && str_ends_with($cu['path'], '/') && str_starts_with($ci['path'], $cu['path']), 'client_uri ist ein übergeordneter Pfad von client_id');
$nonce = bin2hex(random_bytes(16)); $zeit = time();
[$c, $h, $b] = $get('/labelsync.php', ['headers' => ["X-GN-Labels-Zeit: $zeit", "X-GN-Labels-Nonce: $nonce", 'X-GN-Labels-Signatur: ' . hash_hmac('sha256', "GNLS1-REQ\nGET\n/labelsync.php\n\n$zeit\n$nonce", $sec)]]);
t($c === 200 && $h['x-gn-labels-signatur'] === hash_hmac('sha256', "GNLS1-RES\n$nonce\n" . hash('sha256', $b), $sec) && $h['cache-control'] === 'no-store' && !isset($h['set-cookie']) && json_decode($b, true)['ok'], 'labelsync.php über HTTP: signiert, ohne Cookie');
[$c, $h, $b] = $get('/labelsync.php');
t($c === 403 && $b === '' && !isset($h['set-cookie']), 'ohne Signatur: 403, leer, kein Cookie');

[$c, $h, $b] = $get('/labels.php', ['jar' => 'm']);
t($c === 200 && $clean($b) && str_contains($b, 'name="handle"') && str_contains($b, 'CLOUD Act') && !preg_match('/<script(?![^>]*\bsrc=)|\son(click|load|submit|change)=/i', (string)file_get_contents($root . '/labels.php')), 'Gast: Anmeldeformular, US-Hinweis, keine Inline-Skripte');
t(!str_contains($h['referrer-policy'], 'no-referrer'), 'Referrer-Policy: Formulare schicken im Browser ihre Herkunft mit (kein „Origin: null“)');
t($get('/labels.php', ['host' => 'www.site-test.de'])[1]['location'] === 'https://site-test.de/labels.php', 'andere Adresse → Haupt-Adresse');
t($get('/labels.php', ['jar' => 'm', 'post' => ['action' => 'login', 'handle' => FK_HANDLE]])[0] === 403 && $get('/labels.php', ['post' => ['action' => 'login', 'handle' => FK_HANDLE], 'headers' => ['Origin: http://boese.test']])[0] === 403, 'Anmeldung ohne/mit fremder Herkunft: 403');
[$c, $h] = $get('/labels.php', ['jar' => 'm', 'post' => ['action' => 'login', 'handle' => FK_HANDLE], 'headers' => ['Origin: http://site-test.de']]);
t($c === 303 && str_starts_with($h['location'] ?? '', FK_AS . '/authorize?client_id='), 'Anmeldung leitet zum Anmeldeserver');
$state = fk_state()['par']['state']; $before = $sid('m');
$get('/labels.php?cb=1&state=' . rawurlencode($state) . '&iss=' . rawurlencode(FK_AS) . '&code=CODE-OK', ['jar' => 'fremd']);
t(!str_contains($get('/labels.php', ['jar' => 'fremd'])[2], 'Angemeldet als'), 'Rückkehr in fremder Sitzung: nicht angemeldet');
[$c, $h] = $get('/labels.php?cb=1&state=' . rawurlencode($state) . '&iss=' . rawurlencode(FK_AS) . '&code=CODE-OK', ['jar' => 'm']);
t($c === 303 && $h['location'] === 'labels.php' && $before !== '' && $sid('m') !== $before, 'Rückkehr: angemeldet, neue Sitzungs-ID');
[$c, , $b] = $get('/labels.php', ['jar' => 'm']);
t(str_contains($b, 'Angemeldet als') && str_contains($b, '@' . FK_HANDLE) && str_contains($b, 'Code-Fuchs') && str_contains($b, 'name="consent" value="1" required') && str_contains($b, 'weltweit öffentlich') && $clean($b) && !str_contains($b, 'value="flauschbande"'), 'angemeldet: Hinweis, Abzeichen, Häkchen; Vergabe-Abzeichen nicht wählbar');
t($get('/labels.php', ['jar' => 'm', 'post' => ['action' => 'on', 'val' => 'dj', 'consent' => '1'], 'headers' => ['Origin: http://site-test.de']])[0] === 403 && !lbl_badges(FK_DID), 'ohne CSRF-Token: 403');
$post = function (array $p) use ($get): string { $get('/labels.php', ['jar' => 'm', 'csrf' => true, 'post' => $p]); return $get('/labels.php', ['jar' => 'm'])[2]; };
$b = $post(['action' => 'on', 'val' => 'dj']);
t(str_contains($b, 'Ohne deine Einwilligung') && !lbl_badges(FK_DID), 'ohne Häkchen nichts');
$b = $post(['action' => 'on', 'val' => 'dj', 'consent' => '1']);
t((lbl_badges(FK_DID)['dj']['state'] ?? '') === 'on' && str_contains($b, 'Angezeigt'), 'angewählt');
lbl_q("UPDATE lbl_badge SET sent_at = 1 WHERE did = ?", [FK_DID]);
$post(['action' => 'off', 'val' => 'dj']);
t(lbl_badges(FK_DID)['dj']['state'] === 'off', 'abgewählt');
[$c, $h, $b] = $get('/labels.php?export=1', ['jar' => 'm']);
t($c === 200 && str_contains($h['content-disposition'] ?? '', 'ghostlabels.json') && json_decode($b, true)['did'] === FK_DID, 'Auskunft als Datei');

// Wartungsmodus: Widerruf und „alles entfernen“ gehen, sonst nichts; andere Seiten bleiben zu
$post(['action' => 'on', 'val' => 'dj', 'consent' => '1']); $post(['action' => 'on', 'val' => 'furry', 'consent' => '1']);
lbl_invite($o, FK_HANDLE, 'flauschbande');
set_setting('maintenance', '1');
[$c, , $b] = $get('/labels.php');
t($c === 200 && $clean($b) && str_contains($b, 'name="handle"') && str_contains($b, 'Wartungsmodus') && $get('/feedback.php')[0] === 503, 'Wartung: labels.php zum Widerrufen offen, andere Seiten 503');
[$c, , $b] = $get('/labels.php', ['jar' => 'm']);
t($c === 200 && $clean($b) && substr_count($b, 'value="off"') === 2 && !str_contains($b, 'value="on"') && !str_contains($b, 'value="accept"') && str_contains($b, 'value="decline"') && str_contains($b, 'value="delete"') && !str_contains($b, 'name="consent"') && !str_contains($b, 'export=1'), 'Wartung: nur Abwählen, Ablehnen, alles entfernen');
foreach ([['action' => 'on', 'val' => 'artist', 'consent' => '1'], ['action' => 'accept', 'val' => 'flauschbande', 'consent' => '1'], ['action' => 'link'], ['action' => 'unlink']] as $p)
    t(str_contains($post($p), 'Gerade gehen nur Abwählen'), 'Wartung: gesperrt: ' . $p['action']);
t(($row(FK_DID, 'artist')) === null && $row(FK_DID, 'flauschbande')['state'] === 'invited' && !str_starts_with($get('/labels.php?export=1', ['jar' => 'm'])[1]['content-type'], 'application/json'), 'Wartung: nichts Neues, keine Datei');
$post(['action' => 'off', 'val' => 'dj']); $post(['action' => 'decline', 'val' => 'flauschbande']);
t($row(FK_DID, 'dj')['state'] === 'off' && $row(FK_DID, 'flauschbande') === null, 'Wartung: abgewählt und abgelehnt');
lbl_q("UPDATE lbl_badge SET sent_at = 1 WHERE did = ? AND val = 'furry'", [FK_DID]);   // wie nach einem Abgleich
$post(['action' => 'delete', 'sure' => '1']);
t($row(FK_DID, 'furry')['state'] === 'off' && lbl_row('SELECT did FROM lbl_person WHERE did = ?', [FK_DID]) === null, 'Wartung: alles entfernt');
$post(['action' => 'logout']);
[$c, $h] = $get('/labels.php', ['jar' => 'm', 'csrf' => true, 'post' => ['action' => 'login', 'handle' => FK_HANDLE], 'headers' => ['Origin: http://site-test.de']]);
$get('/labels.php?cb=1&state=' . rawurlencode(fk_state()['par']['state']) . '&iss=' . rawurlencode(FK_AS) . '&code=CODE-OK', ['jar' => 'm']);
t($c === 303 && str_contains($get('/labels.php', ['jar' => 'm'])[2], 'Angemeldet als'), 'Wartung: Anmelden geht');
touch($tmp . '/aus');
t($get('/labels.php')[0] === 503, 'Wartung ohne Einrichtung: 503 wie überall');
unlink($tmp . '/aus');
set_setting('maintenance', '0');
$post(['action' => 'on', 'val' => 'dj', 'consent' => '1']);
$b = $post(['action' => 'delete']);
t(str_contains($b, 'Häkchen zur Bestätigung') && lbl_row('SELECT did FROM lbl_person WHERE did = ?', [FK_DID]) !== null, 'Löschen nur mit Bestätigung');
$post(['action' => 'delete', 'sure' => '1']);
t(lbl_row('SELECT did FROM lbl_person WHERE did = ?', [FK_DID]) === null, 'alles entfernt');
$post(['action' => 'logout']);
t(str_contains($get('/labels.php', ['jar' => 'm'])[2], 'name="handle"'), 'abgemeldet');
$n429 = 0; for ($i = 0; $i < 12; $i++) { $get('/labels.php', ['jar' => 'r', 'csrf' => $i > 0, 'post' => ['action' => 'login', 'handle' => 'x'], 'headers' => ['Origin: http://site-test.de']]); if (str_contains($get('/labels.php', ['jar' => 'r'])[2], 'Zu viele Anmeldeversuche')) $n429++; }
t($n429 > 0, 'Ratenbegrenzung beim Anmeldestart');

// Zentrale
$get('/login?as=' . $owner, ['jar' => 'o']);
[$c, , $b] = $get('/admin.php?tab=ghostlabels', ['jar' => 'o']);
t($c === 200 && $clean($b) && str_contains($b, 'value="lbl_def_new"') && str_contains($b, 'value="lbl_invite"') && str_contains($b, 'value="ghostnode-team"'), 'Zentrale Besitzerin: alles');
$get('/login?as=' . $admin, ['jar' => 'a']);
$b = $get('/admin.php?tab=ghostlabels', ['jar' => 'a'])[2];
t(str_contains($b, 'value="lbl_pause"') && !str_contains($b, 'value="lbl_def_new"') && !str_contains($b, 'value="lbl_invite"'), 'Admin: moderieren, nicht vergeben, keine Definitionen');
$get('/admin.php', ['jar' => 'o', 'csrf' => true, 'post' => ['tab' => 'ghostlabels', 'action' => 'lbl_pause', 'on' => '1']]);
t(setting('lbl_pause', '0') === '1' || (string)$one("SELECT value FROM settings WHERE key = 'lbl_pause'") === '1', 'Aktion über die Zentrale');
$get('/login?as=' . $rootU, ['jar' => 'w']);
$get('/admin.php', ['jar' => 'w', 'csrf' => true, 'post' => ['tab' => 'ghostlabels', 'action' => 'lbl_def_new', 'val' => 'root-wert'] + $def]);
t((int)$one("SELECT COUNT(*) FROM lbl_badge_def WHERE val = 'root-wert'") === 0, 'RootAdmin per Formular: kein eigenes Abzeichen');
t(str_contains($get('/datenschutz.php')[2], 'id="ghostlabels"'), 'Datenschutzseite');

touch($tmp . '/aus');
[$c, , $b] = $get('/labels.php');
t($c === 200 && str_contains($b, 'noch nicht eingerichtet') && !str_contains($b, 'name="handle"'), 'ohne Einrichtung: „noch nicht eingerichtet“');
t($get('/labels-client.json')[0] === 404 && $get('/labelsync.php')[0] === 404, 'ohne Einrichtung: Client-Angaben und Abgleich 404');
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Fatal|Notice|Deprecated)/', $log) && !str_contains($log, 'GEHEIM-'), 'Server-Log ohne PHP-Meldungen und ohne Token');
proc_terminate($proc);

echo $fails ? "$fails von $n fehlgeschlagen\n" : "Alle $n Tests bestanden\n";
exit($fails ? 1 : 0);
