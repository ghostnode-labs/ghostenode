<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Startansicht der 18+-Galerie (inc/modules/nsfwstart.php): bearbeitbare Textblöcke (de/en, Platzhalter, Prüfung,
 * nur reiner Text, Kernsätze, nur Besitzerin, Audit) und die Kacheln (nur erlaubte Quellen). Nur Mocks, keine echten Konten.
 *   php tools/tests/nsfw_start_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_start_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnst-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
require __DIR__ . '/../../inc/modules/nsfwsocial.php';
require __DIR__ . '/../../inc/modules/nsfwstart.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();
set_setting('nsfw_start_texts', '');
set_setting('nsfw_cfg', '{}');
set_setting('discord_nsfw_off', '');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };

// ---- Schlüssel genau wie vorgegeben (externer Textgenerator füllt sie als JSON)
$want = ['hero_title', 'hero_subtitle', 'intro', 'rules_summary', 'source_e621', 'source_danbooru', 'source_gelbooru', 'source_rule34', 'source_yandere', 'source_konachan', 'source_iwara',
    'source_reddit', 'source_redgifs', 'source_x', 'source_pixiv', 'quickstart_hint', 'privacy_hint', 'safety_footer', 'panic_notice', 'empty_favorites', 'empty_saved'];
t(array_keys(NSFW_START_KEYS) === $want, 'Schlüssel genau wie vorgegeben (' . count($want) . ')');
t(nsfw_start_text('hero_subtitle', 'de') === '[[Platzhalter: hero_subtitle – kurzer Untertitel]]' && nsfw_start_text('hero_subtitle', 'en') === '[[Placeholder: hero_subtitle – short subtitle]]', 'ohne Eintrag: sichtbare Platzhalter (de/en)');
t(nsfw_start_text('intro', 'fr') === nsfw_start_text('intro', 'de'), 'unbekannte Sprache → Deutsch');
t(str_ends_with(nsfw_start_full('safety_footer', 'de'), 'Panik schaltet alles ab. Inhalte mit Minderjährigen sind ausnahmslos verboten und werden gesperrt.')
  && str_ends_with(nsfw_start_full('panic_notice', 'de'), 'Panik schaltet alles ab.') && str_ends_with(nsfw_start_full('safety_footer', 'en'), 'Content involving minors is strictly forbidden and gets blocked.'), 'Kernsätze werden vom Code angehängt');

// ---- Prüfen
$r = nsfw_start_parse('kein json');
t($r['errors'] && !$r['texts'], 'kein JSON → Fehler');
$r = nsfw_start_parse(json_encode(['de' => ['hero_title' => 'Hallo', 'quatsch' => 'x'], 'fr' => ['intro' => 'x'], 'en' => ['intro' => ['a']]]));
t(count($r['errors']) === 3 && $r['texts']['de']['hero_title'] === 'Hallo' && !isset($r['texts']['de']['quatsch']), 'unbekannter Schlüssel, unbekannte Sprache, kein Text → je ein Fehler; Gültiges bleibt');
$r = nsfw_start_parse(json_encode(['de' => ['hero_title' => str_repeat('a', 81), 'hero_subtitle' => str_repeat('b', 200), 'intro' => str_repeat('c ', 401)]]));
t(count($r['errors']) === 2 && isset($r['texts']['de']['hero_subtitle']), 'Längen: Titel ≤ 80, Einzeiler ≤ 200, Einleitung ≤ 800');
$r = nsfw_start_parse(json_encode(['de' => ['hero_subtitle' => '<b>fett</b> &lt;script&gt;alert(1)&lt;/script&gt; <img src=x onerror=alert(1)>Ende', 'rules_summary' => "- eins\n• zwei\n<li>drei</li>", 'intro' => "Zeile 1\n\n\n\nZeile 2 \u{202E}x"],
    'en' => ['rules_summary' => ['one', 'two']]]));
$d = $r['texts']['de'];
t(!$r['errors'] && $d['hero_subtitle'] === 'fett alert(1) Ende' , 'nur reiner Text: Tags (auch als Entity) entfernt – „' . $d['hero_subtitle'] . '“');
t($d['rules_summary'] === "eins\nzwei\ndrei" && $r['texts']['en']['rules_summary'] === "one\ntwo", 'Regeln: Aufzählungszeichen weg, Zeilen; auch als Liste');
t($d['intro'] === "Zeile 1\n\nZeile 2 x", 'Einleitung: Leerzeilen begrenzt, Richtungs-Steuerzeichen entfernt');

// ---- Speichern nur Besitzerin, Audit, beide Datenbanken
$GLOBALS['__sa_superuser'] = false;
t(str_contains($err(fn() => nsfw_start_save(['de' => ['hero_title' => 'X']])), 'Nur die Besitzerin') && setting('nsfw_start_texts', '') === '', 'andere dürfen nicht speichern');
$GLOBALS['__sa_superuser'] = true;
$a0 = (int)site_db()->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'NSFW-Galerie: Texte%'")->fetchColumn();
$p = nsfw_start_parse(json_encode(['de' => ['hero_title' => 'Galerie <i>neu</i>', 'safety_footer' => 'Pass auf dich auf.', 'panic_notice' => 'Gerade ist alles aus.'], 'en' => ['hero_title' => 'Gallery "new"']]));
nsfw_start_save($p['texts']);
$a1 = (int)site_db()->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'NSFW-Galerie: Texte%'")->fetchColumn();
$st = nsfw_start_stored();
t($st['de']['hero_title'] === 'Galerie neu' && $st['en']['hero_title'] === 'Gallery "new"' && $a1 === $a0 + 1, 'gespeichert (' . $engine . ') und im Audit-Log');
t(nsfw_start_full('safety_footer', 'de') === 'Pass auf dich auf. Panik schaltet alles ab. Inhalte mit Minderjährigen sind ausnahmslos verboten und werden gesperrt.', 'eigener Text + fester Kernsatz');
nsfw_start_save(['de' => ['hero_title' => '']]);
t(!isset(nsfw_start_stored()['de']['hero_title']) && nsfw_start_stored()['en']['hero_title'] === 'Gallery "new"', 'leerer Text → zurück auf Platzhalter, andere bleiben');
set_setting('nsfw_start_texts', json_encode(['de' => ['hero_subtitle' => '<script>x</script>Hi', 'nope' => 'x', 'intro' => str_repeat('z', 900)]]));
$st = nsfw_start_stored();
t($st['de'] === ['hero_subtitle' => 'xHi'], 'auch von Hand in die Einstellung geschrieben: bereinigt, Unbekanntes/zu Langes ignoriert');

// ---- Ausgabe immer maskiert, beide Sprachen, Platzhalter markiert
nsfw_start_save(['de' => ['hero_subtitle' => 'a & b " c'], 'en' => ['hero_subtitle' => "x' y"]]);
$h = nsfw_start_html('hero_subtitle');
t(str_contains($h, 'a &amp; b &quot; c') && str_contains($h, 'x&#039; y') && str_contains($h, 'lang="en" class="nl-l" hidden'), 'maskiert, Englisch zunächst verborgen');
t(str_contains(nsfw_start_html('intro'), 'nl-ph'), 'Platzhalter erkennbar markiert');
t(str_contains(nsfw_start_html('safety_footer'), '<strong class="nl-core">Panik schaltet alles ab.'), 'Kernsatz steht außerhalb des bearbeitbaren Teils');

// ---- Kacheln: nur die übergebenen (erlaubten) Quellen, Abzeichen; Editor nur für die Besitzerin
$prov = fn(array $ids) => array_intersect_key(['e621' => ['name' => 'e621', 'icon' => '🦊', 'hint' => 'h', 'needs_key' => false], 'rule34' => ['name' => 'Rule34', 'icon' => '🔞', 'hint' => 'h', 'needs_key' => true],
    'redgifs' => ['name' => 'RedGIFs', 'icon' => '🎬', 'hint' => 'h', 'needs_key' => false], 'pixiv' => ['name' => 'Pixiv', 'icon' => '🅿', 'hint' => 'h', 'needs_key' => false], 'waifuim' => ['name' => 'waifu.im', 'icon' => '💮', 'hint' => 'Zufallsbilder', 'needs_key' => false]], array_flip($ids));
$GLOBALS['__sa_access'] = ['redgifs' => 'alle', 'pixiv' => 'besitzerin'];
$GLOBALS['__nsfw_start_until'] = mktime(12, 0, 0, 3, 1, 2027);
$own = nsfw_start_render($prov(['e621', 'rule34', 'redgifs', 'pixiv']), ['owner' => true, 'until' => nsfw_start_until([]), 'keys_missing' => ['Rule34'], 'saved' => [['id' => 'ab', 'provider' => 'e621', 'name' => 'Füchse <3', 'q' => 'fox']], 'favs' => []]);
t(str_contains($own, 'data-open="pixiv"') && str_contains($own, 'Grauzone · nur du') && str_contains($own, 'data-open="redgifs"') && str_contains($own, 'id="nlEditBtn"'), 'Besitzerin: Pixiv-Kachel (Grauzone · nur du), Texte bearbeiten');
t(str_contains($own, 'Verified 18+ bis 01.03.2027') && str_contains($own, 'Panik aus') && str_contains($own, '🔑 Schlüssel nötig') && str_contains($own, 'Rule34 braucht einen kostenlosen API-Schlüssel'), 'Status-Chips und Schlüssel-Hinweis');
t(str_contains($own, 'Füchse &lt;3') && str_contains($own, 'data-runsaved="ab"') && str_contains($own, '🎬 Furry') === defined('NSFW_REDGIFS_FURRY_TAGS'), 'gespeicherte Suchen maskiert; RedGIFs-Schnellstart');
t(substr_count($own, 'btn-gold') === 1, 'genau eine hervorgehobene Aktion');
$user = nsfw_start_render($prov(['e621', 'waifuim']), ['owner' => false, 'favs' => [], 'saved' => [['id' => 'x', 'provider' => 'pixiv', 'name' => 'geheim', 'q' => 'a']]]);
t(!str_contains($user, 'pixiv') && !str_contains($user, 'nlEditBtn') && !str_contains($user, 'geheim') && str_contains($user, 'data-open="waifuim"') && str_contains($user, 'Zufallsbilder'), 'normales 18+-Konto: nur seine Quellen, keine fremden gespeicherten Suchen, kein Editor');
t(str_contains($user, '[[Platzhalter: empty_favorites') && str_contains($user, nsfw_start_placeholder('empty_saved', 'en')), 'leere Favoriten/Suchen: Texte aus den Feldern');
t(str_contains($user, 'data-no-i18n') && !preg_match('/<script/i', $user . $own), 'kein Skript in der Startansicht, Texte nicht automatisch übersetzt');
$fav = nsfw_post('e621', '5', 'https://static1.e621.net/data/a.jpg', '', '', 'jpg', 1, 1, 'e', 0, 0, ['fox'], [], [], nsfw_provider('e621'), '');
$withFav = nsfw_start_render($prov(['e621']), ['owner' => false, 'favs' => [$fav], 'saved' => []]);
t(str_contains($withFav, 'class="nl-fav"') && str_contains($withFav, 'referrerpolicy="no-referrer"') && str_contains((string)file_get_contents(__DIR__ . '/../../assets/css/nsfw.css'), '.nl-fav img { width: 100%; height: 100%; object-fit: cover; display: block; filter: blur(18px)'), 'Favoriten-Vorschau: standardmäßig unscharf (auch ohne JavaScript)');
$ed = nsfw_start_editor_html();
t(str_contains($ed, 'JSON einfügen (de/en)') && substr_count($ed, 'data-ek=') === 2 * count($want) && str_contains($ed, 'Auftrag für Grok'), 'Editor: JSON-Feld, je Schlüssel und Sprache ein Feld, Auftrag für Grok');
$pr = nsfw_start_prompt();
t(str_contains($pr, 'Nie Minderjährige') && str_contains($pr, 'Consent') && !array_filter($want, fn($k) => !str_contains($pr, '- ' . $k . ' (')), 'Grok-Auftrag: alle Schlüssel, harte Grenzen (Minderjährige, Einvernehmlichkeit)');

// ---- Panik-Seite: nur der Hinweis
nsfw_start_save(['de' => ['panic_notice' => 'Gerade ist alles aus.']]);
$pz = nsfw_start_panic_html();
t(str_contains($pz, '18+ ist gerade aus (Panik)') && str_contains($pz, 'Gerade ist alles aus. Panik schaltet alles ab.') && !str_contains($pz, 'data-open') && !str_contains($pz, '<script'), 'Panik-Seite: nur Hinweis + Kernsatz');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
ob_end_flush();
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
