<?php
/**
 * Tests für das Hilfe-Wiki (hilfe.php, Admin → 📚 Hilfe-Wiki, inc/modules/hilfe.php): Sprachen mit Rückfall, Kategorien, Suche, Versionen mit Diff und
 * Wiederherstellen, kleines Markdown (alles maskiert), Verlinkung, Import hochgeladener Dateien – nur Testdaten.
 *   php tools/tests/help94_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/help94_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen, siehe README)
 */
require __DIR__ . '/_w94b.php';
require $root . '/inc/modules/hilfe.php';
hw_schema();

t(isset(PERMISSIONS['help.edit']) && isset(PAGE_DEFAULTS['hilfe.php']) && PAGE_DEFAULTS['hilfe.php'][4] === 'public', 'Recht help.edit + Seitenregister hilfe.php (' . $engine . ')');
$tabs = db_tables($db);
t(in_array('help_articles', $tabs, true) && in_array('help_texts', $tabs, true) && in_array('help_revs', $tabs, true) && in_array('help_cats', $tabs, true), 'Tabellen angelegt');
$rEd = $mkrole(['admin.access', 'help.edit']); $rPlain = $mkrole(['admin.access']);
$U = ['ed' => $mkuser('ed', $rEd), 'plain' => $mkuser('plain', $rPlain)];

// ---------- Hilfen ----------
t(hw_slug('Über Äpfel & Öl!') === 'ueber-aepfel-oel' && hw_slug('  ') === '' && hw_slug('../../x') === 'x', 'Kennung wird bereinigt');
t(hw_pick_lang('fr') === 'fr' && hw_pick_lang(null, 'ja-JP,ja;q=0.9,en;q=0.8') === 'ja' && hw_pick_lang(null, 'es-ES,es') === 'de' && hw_pick_lang('xx', 'en') === 'de', 'Sprachwahl: ?l=, Browser-Sprache, Standard Deutsch');

// ---------- Kategorien + Artikel ----------
hw_cat_save('start', '🚀', 10, ['de' => 'Erste Schritte', 'en' => 'Getting started']);
hw_cat_save('tools', '🧰', 20, ['de' => 'Werkzeuge', 'ja' => 'ツール']);
$cats = hw_cats('fr');
t(count($cats) === 2 && $cats[0]['title'] === 'Getting started' && $cats[1]['title'] === 'Werkzeuge', 'Kategorien: Titel mit Rückfall (fr → en → de)');
t(throws(fn() => hw_cat_save('', '', 0, ['de' => 'x']), '/Kennung/') && throws(fn() => hw_cat_save('x', '', 0, []), '/Titel/'), 'Kategorie: Pflichtangaben');

[$aid, $rev] = hw_save(['slug' => 'start', 'lang' => 'de', 'title' => 'Erste Schritte', 'summary' => 'So geht es los', 'keywords' => 'anmelden login', 'body' => "## Anmelden\nMit **VRChat** anmelden.\n- Punkt 1\n- Punkt 2\n\nSiehe [[freunde]] und [[gibtsnicht|Fehlt]].", 'cat' => 'start', 'icon' => '🚀', 'sort' => 10], $U['ed']);
t($aid > 0 && $rev === 1, 'Artikel angelegt (Version 1)');
[$aid2, $rev2] = hw_save(['slug' => 'start', 'lang' => 'de', 'title' => 'Erste Schritte', 'summary' => 'So geht es los', 'keywords' => 'anmelden login', 'body' => "## Anmelden\nMit **VRChat** anmelden.\n- Punkt 1\n- Punkt 2\n\nSiehe [[freunde]] und [[gibtsnicht|Fehlt]]."], $U['ed']);
t($aid2 === $aid && $rev2 === 1 && (int)q1('SELECT COUNT(*) FROM help_revs WHERE article_id = ?', [$aid]) === 1, 'unveränderter Text: keine neue Version');
hw_save(['slug' => 'start', 'lang' => 'en', 'title' => 'Getting started', 'summary' => 'How to begin', 'keywords' => 'login sign in', 'body' => "## Sign in\nSign in with **VRChat**."], $U['ed']);
hw_save(['slug' => 'freunde', 'lang' => 'de', 'title' => 'Freunde & Orte', 'summary' => 'Die Freundesliste', 'keywords' => 'friends', 'body' => 'Alle Freunde im Blick.', 'cat' => 'tools', 'icon' => '👥', 'sort' => 20], $U['ed']);
hw_save(['slug' => 'geheim', 'lang' => 'de', 'title' => 'Entwurf', 'body' => 'noch nicht fertig', 'hidden' => 1], $U['ed']);
t(throws(fn() => hw_save(['slug' => 'x', 'lang' => 'de', 'title' => '', 'body' => 'a'], 1), '/Titel/') && throws(fn() => hw_save(['slug' => '', 'lang' => 'de', 'title' => 'a'], 1), '/Kennung/') && throws(fn() => hw_save(['slug' => 'x', 'lang' => 'zz', 'title' => 'a'], 1), '/Sprache/') && throws(fn() => hw_save(['slug' => 'x', 'lang' => 'de', 'title' => 'a', 'cat' => 'nope'], 1), '/Kategorie/'), 'Pflichtangaben und unbekannte Kategorie');

// ---------- Sprachen + Rückfall ----------
$g = hw_get('start', 'en'); t($g && $g['lang'] === 'en' && !$g['fallback'] && $g['langs'] === ['de', 'en'] || ($g && $g['lang'] === 'en' && !$g['fallback']), 'Fassung in der gewünschten Sprache');
$g = hw_get('start', 'fr'); t($g && $g['lang'] === 'en' && $g['fallback'], 'fr fehlt → Rückfall Englisch (mit Hinweis-Flag)');
$g = hw_get('freunde', 'ja'); t($g && $g['lang'] === 'de' && $g['fallback'], 'nur Deutsch vorhanden → Rückfall Deutsch');
t(hw_get('geheim', 'de') === null && hw_get('geheim', 'de', true) !== null && hw_get('gibtsnicht', 'de') === null, 'versteckte Artikel nur mit Bearbeitungsrecht; unbekannt = null');
t(count(hw_list('de')) === 2 && count(hw_list('de', true)) === 3, 'Liste ohne/mit versteckten');

// ---------- Markdown ----------
$known = ['freunde' => 'Freunde & Orte'];
$h = hw_md("# Titel\n## Zwei\n### Drei\nText mit **fett**, *kursiv* und `<code>`.\n\n1. eins\n2. zwei\n\n- a\n- b\n\n> Zitat\n\n---\n```\n<b>roh</b>\n```\n[Link](https://example.com/x?a=1&b=2) [[freunde]] [[nix|Fehlt]]", 'de', $known);
t(str_contains($h, '<h2 id="titel">Titel</h2>') && str_contains($h, '<h3 id="zwei">') && str_contains($h, '<h4 id="drei">') && str_contains($h, '<b>fett</b>') && str_contains($h, '<i>kursiv</i>') && str_contains($h, '<code>&lt;code&gt;</code>'), 'Markdown: Überschriften, fett, kursiv, Code');
t(str_contains($h, '<ol>') && str_contains($h, '<ul>') && str_contains($h, '<blockquote>Zitat</blockquote>') && str_contains($h, '<hr>') && str_contains($h, '<pre><code>&lt;b&gt;roh&lt;/b&gt;</code></pre>'), 'Markdown: Listen, Zitat, Linie, Codeblock maskiert');
t(str_contains($h, 'href="https://example.com/x?a=1&amp;b=2"') && str_contains($h, 'rel="noopener noreferrer"') && str_contains($h, 'class="hw-link" href="hilfe.php?a=freunde&amp;l=de">Freunde &amp; Orte</a>') && str_contains($h, 'hw-link hw-missing') && str_contains($h, '>Fehlt</a>'), 'Markdown: externe Links, Artikel-Verweise (bekannt/fehlt)');
$x = hw_md("<script>alert(1)</script> <img src=x onerror=alert(1)> [x](javascript:alert(1)) [y](data:text/html,hi) **<u>fett</u>** [[a\"b]] ![i](https://e.test/i.png) <b>", 'de', []);
t(!str_contains($x, '<script') && !str_contains($x, '<img') && !str_contains($x, '<u>') && !str_contains($x, 'href="javascript') && !str_contains($x, 'href="data') && str_contains($x, '&lt;script&gt;') && !preg_match('/<(?!\/?(p|b|i|a|br)\b)/', $x), 'Markdown: HTML, javascript:-/data:-Links und Bilder kommen nie durch ' . $x);
t(!str_contains(hw_md("\x01 0 \x02 `a`", 'de', []), "\x01"), 'Markdown: Steuerzeichen der Platzhalter werden entfernt');

// ---------- 🔞-Schutz ----------
hw_save(['slug' => 'tools', 'lang' => 'de', 'title' => 'Werkzeuge', 'body' => "Normal\n- 🔞 geheimes Detail\n  - Unterpunkt\n## 🔞 Bereich\nalles geheim"], $U['ed']);
$g = hw_get('tools', 'de');
t(str_contains($g['text']['body'], '🔞 ***') && !str_contains($g['text']['body'], 'geheimes Detail') && !str_contains($g['text']['body'], 'Unterpunkt') && !str_contains($g['text']['body'], 'alles geheim'), '🔞-Details werden beim Speichern entfernt');

// ---------- Suche ----------
$res = hw_search('anmelden', 'de');
t(count($res) === 1 && $res[0]['slug'] === 'start' && $res[0]['score'] > 0, 'Suche: Treffer in Stichwörtern/Text');
t(count(hw_search('sign in', 'en')) === 1 && hw_search('sign in', 'en')[0]['lang'] === 'en', 'Suche in der Sprache');
t(count(hw_search('freunde zzzz', 'de')) === 0 && hw_search('a', 'de') === [] && hw_search('', 'de') === [], 'Suche: alle Wörter nötig, zu kurz/leer = nichts');
t(hw_search('geheim entwurf', 'de') === [] && hw_search('entwurf', 'de') === [], 'Suche findet keine versteckten Artikel');
$f = hw_search('freunde', 'ja');
t(count($f) === 1 && $f[0]['fallback'] === true, 'Suche: Treffer aus Rückfall-Sprache gekennzeichnet');
hw_save(['slug' => 'xss', 'lang' => 'de', 'title' => 'Titel <script>', 'body' => 'Text <b>x</b> <script>alert(1)</script> suchwort'], $U['ed']);
t(str_contains(hw_search('suchwort', 'de')[0]['snippet'], 'suchwort') && !str_contains(hw_search('suchwort', 'de')[0]['snippet'], '>'), 'Suche: Snippet ohne Markdown-Zeichen (die Seite maskiert zusätzlich)');

// ---------- Versionen, Diff, Wiederherstellen ----------
hw_save(['slug' => 'start', 'lang' => 'de', 'title' => 'Erste Schritte', 'summary' => 'So geht es los', 'keywords' => 'anmelden login', 'body' => "## Anmelden\nMit **VRChat** anmelden.\n- Punkt 1\n- Punkt 3 neu\n\nSiehe [[freunde]].", 'note' => 'Text geändert'], $U['ed']);
$revs = hw_revs($aid, 'de');
t(count($revs) === 2 && $revs[0]['rev'] === 2 && $revs[0]['note'] === 'Text geändert' && $revs[1]['rev'] === 1, 'Versionen: neueste zuerst, mit Notiz');
$old = hw_rev((int)$revs[1]['id']); $cur = hw_get('start', 'de')['text'];
$ops = hw_diff($old['body'], $cur['body']);
$sig = implode('', array_map(fn($o) => $o[0], $ops));
t(str_contains($sig, '-') && str_contains($sig, '+') && in_array(['-', '- Punkt 2'], $ops, true) && in_array(['+', '- Punkt 3 neu'], $ops, true) && in_array([' ', '- Punkt 1'], $ops, true), 'Diff: entfernt/neu/gleich');
t(hw_diff('a', 'a') === [[' ', 'a']] && hw_diff('', 'x') === [['+', 'x']] && hw_diff('x', '') === [['-', 'x']], 'Diff: Randfälle');
$dh = hw_diff_html(hw_diff("a\n<b>", "a\n<i>"));
t(str_contains($dh, '&lt;b&gt;') && str_contains($dh, '&lt;i&gt;') && !str_contains($dh, '<b>') && str_contains($dh, 'class="hw-add"') && str_contains($dh, 'class="hw-del"'), 'Diff-HTML maskiert den Text');
$big = implode("\n", range(1, 700)); $big2 = implode("\n", range(2, 701));
t(count(hw_diff($big, $big2)) > 0, 'Diff: sehr lange Texte brechen nicht ab');
[, $nr] = hw_restore((int)$revs[1]['id'], $U['ed']);
t($nr === 3 && str_contains(hw_get('start', 'de')['text']['body'], 'Punkt 2') && hw_revs($aid, 'de')[0]['note'] === 'Wiederhergestellt: Version 1' && count(hw_revs($aid, 'de')) === 3, 'Wiederherstellen: wird neue Version 3, nichts geht verloren');
t(throws(fn() => hw_restore(999999, 1), '/nicht gefunden/'), 'Wiederherstellen: unbekannte Version');
for ($i = 0; $i < HW_KEEP_REVS + 3; $i++) hw_save(['slug' => 'lang', 'lang' => 'de', 'title' => 'L', 'body' => 'v' . $i], 1);
$lid = (int)q1("SELECT id FROM help_articles WHERE slug = 'lang'");
t((int)q1('SELECT COUNT(*) FROM help_revs WHERE article_id = ?', [$lid]) === HW_KEEP_REVS, 'höchstens ' . HW_KEEP_REVS . ' Versionen je Artikel und Sprache');

// ---------- Import ----------
$idx = json_encode(['version' => 1, 'langs' => ['de', 'en'], 'categories' => [['id' => 'imp', 'icon' => '📥', 'title' => ['de' => 'Importiert', 'en' => 'Imported']]], 'articles' => [['id' => 'imp1', 'cat' => 'imp', 'icon' => '1️⃣'], ['id' => 'imp2', 'cat' => 'imp', 'icon' => '2️⃣']]]);
$md = fn($t, $b) => "---\ntitle: $t\nsummary: Kurz $t\nkeywords: k1 k2\n---\n$b";
$files = ['help/index.json' => $idx, 'help/de/imp1.md' => $md('Eins', "## Teil\nText 🔞 versteckt\n- ok"), 'help/en/imp1.md' => $md('One', 'Body one'), 'help/de/imp2.md' => $md('Zwei', 'Body zwei'),
    'help/de/evil.md' => $md('Evil', '<script>x</script>'), 'help/readme.txt' => 'nope', 'help/de/big.md' => str_repeat('x', HW_IMPORT_MAX_BYTES + 1), 'help/de/bin.md' => "\xFF\xFE\x00"];
$res = hw_import($files, $U['ed']);
t($res['cats'] === 1 && $res['texts'] === 4 && $res['articles'] === 3 && count($res['skipped']) === 3, 'Import: Kategorie, Texte, Übersprungenes (Textdatei, zu groß, kein UTF-8) ' . json_encode($res));
$i1 = hw_get('imp1', 'en'); $i1d = hw_get('imp1', 'de');
t($i1['text']['title'] === 'One' && $i1d['text']['summary'] === 'Kurz Eins' && $i1d['article']['cat'] === 'imp' && $i1d['article']['icon'] === '1️⃣' && !str_contains($i1d['text']['body'], 'versteckt') && str_contains($i1d['text']['body'], '🔞 ***'), 'Import: Front-Matter, Kategorie, Symbol, 🔞 entfernt');
t(!str_contains(hw_md(hw_get('evil', 'de')['text']['body'], 'de'), '<script'), 'Import: HTML im Text wird beim Anzeigen maskiert');
$sortOk = (int)hw_get('imp1', 'de')['article']['sort'] === 10 && (int)hw_get('imp2', 'de')['article']['sort'] === 20;
t($sortOk, 'Import: Reihenfolge aus index.json');
$res2 = hw_import($files, $U['ed']);
t($res2['texts'] === 0 && $res2['unchanged'] === 4 && (int)q1('SELECT COUNT(*) FROM help_revs WHERE article_id = ?', [(int)hw_article_row('imp1')['id']]) === 2, 'Import ein zweites Mal: nichts doppelt, keine neuen Versionen');
$files['help/de/imp2.md'] = $md('Zwei', 'Body zwei neu');
$res3 = hw_import(['help/de/imp2.md' => $files['help/de/imp2.md']], $U['ed']);
t($res3['texts'] === 1 && hw_revs((int)hw_article_row('imp2')['id'], 'de')[0]['note'] === 'Import', 'Import: geänderter Text → neue Version mit Hinweis „Import“');
hw_save(['slug' => 'late', 'lang' => 'de', 'title' => 'Spät', 'body' => 'x'], 1);
$res4 = hw_import(['index.json' => json_encode(['categories' => [], 'articles' => [['id' => 'late', 'cat' => 'imp', 'icon' => '⏰']]])], $U['ed']);
t(hw_article_row('late')['cat'] === 'imp' && hw_article_row('late')['icon'] === '⏰', 'Import: index.json in späterem Durchgang ordnet bestehende Artikel ein');
t(throws(fn() => hw_import(array_fill(0, HW_IMPORT_MAX_FILES + 1, 'x'), 1), '/Zu viele/') && hw_import(['index.json' => '{kaputt'], 1)['skipped'] !== [], 'Import: Obergrenze und kaputtes JSON');
hw_delete((int)hw_article_row('late')['id']); hw_cat_delete('imp');
t(hw_article_row('late') === null && (int)q1("SELECT COUNT(*) FROM help_cats WHERE slug = 'imp'") === 0 && hw_article_row('imp1')['cat'] === '', 'Löschen: Artikel; Kategorie löschen lässt Artikel ohne Kategorie');

// ---------- HTTP ----------
w94b_server(['hilfe.php', 'admin.php']);
$jE = w94b_login($U['ed']); $jP = w94b_login($U['plain']);
$r = req('/hilfe.php');
t($r['code'] === 200 && str_contains($r['body'], 'Erste Schritte') && str_contains($r['body'], 'class="hw-lang"') && str_contains($r['body'], 'Werkzeuge') && !str_contains($r['body'], 'Entwurf'), 'hilfe.php: Übersicht für Gäste, ohne versteckten Artikel');
$r = req('/hilfe.php?a=start&l=en');
t($r['code'] === 200 && str_contains($r['body'], '<html lang="en"') && str_contains($r['body'], 'Getting started') && str_contains($r['body'], '<b>VRChat</b>') && !str_contains($r['body'], 'noch nicht auf') && !str_contains($r['body'], '✎ Bearbeiten'), 'Artikel auf Englisch, Gast ohne Bearbeiten-Knopf');
$r = req('/hilfe.php?a=start&l=fr');
t(str_contains($r['body'], 'Fassung auf <b>English</b>') && str_contains($r['body'], 'lang="en"'), 'fehlende Sprache: Hinweis + Rückfall');
$r = req('/hilfe.php?a=start&l=de');
t(str_contains($r['body'], 'href="hilfe.php?a=freunde&amp;l=de"') && str_contains($r['body'], 'hw-missing') && str_contains($r['body'], '<ul>'), 'Verweis zwischen Artikeln als Link');
$r = req('/hilfe.php', '', null, ['Accept-Language: ja-JP,ja;q=0.9']);
t(str_contains($r['body'], '<a href="hilfe.php?l=ja"') && str_contains($r['body'], 'aria-current="true"'), 'Browser-Sprache wählt die Sprachumschaltung vor');
$r = req('/hilfe.php?a=nix');
t($r['code'] === 404 && str_contains($r['body'], 'Artikel nicht gefunden'), 'unbekannter Artikel → 404');
$r = req('/hilfe.php?a=geheim');
t($r['code'] === 404, 'versteckter Artikel → 404 für Gäste');
$r = req('/hilfe.php?a=geheim&l=de', $jE);
t($r['code'] === 200 && str_contains($r['body'], 'Entwurf') && str_contains($r['body'], '✎ Bearbeiten') && str_contains($r['body'], 'versteckt'), 'versteckter Artikel für Bearbeitende + Bearbeiten-Knopf');
$r = req('/hilfe.php?a=xss&l=de');
t(!str_contains($r['body'], '<script>alert(1)') && str_contains($r['body'], '&lt;script&gt;alert(1)'), 'Artikel mit Script im Text: maskiert');
$r = req('/hilfe.php?q=' . urlencode('anmelden') . '&l=de');
t(str_contains($r['body'], '1 Treffer') && str_contains($r['body'], 'hilfe.php?a=start'), 'Suche: Trefferliste');
$r = req('/hilfe.php?q=' . urlencode('<script>alert(1)</script>') . '&l=de');
t(!str_contains($r['body'], '<script>alert(1)') && !str_contains($r['body'], '<scriptalert') && str_contains($r['body'], 'value="&lt;script&gt;alert(1)&lt;/script&gt;"'), 'Suche: Eingabe maskiert');
$r = req('/hilfe.php?q=suchwort&l=de');
t(!str_contains($r['body'], '<script>alert(1)') && !str_contains($r['body'], '<scriptalert') && str_contains($r['body'], '&lt;script alert') && str_contains($r['body'], 'suchwort'), 'Suche: Auszug maskiert');

// Admin
$r = req('/admin.php?tab=help', $jE);
t($r['code'] === 200 && str_contains($r['body'], 'Hilfe-Artikel') && str_contains($r['body'], 'name="files[]"') && str_contains($r['body'], 'name="_csrf"') && str_contains($r['body'], 'enctype="multipart/form-data"'), 'Admin → Hilfe-Wiki mit Recht: Liste, Import-Formular mit CSRF');
t(str_contains($r['body'], 'geheim') && str_contains($r['body'], 'versteckt'), 'Admin-Liste zeigt auch versteckte');
$r = req('/admin.php?tab=help&a=start&l=de', $jE);
t(str_contains($r['body'], 'name="body"') && str_contains($r['body'], 'Versionen (') && str_contains($r['body'], 'Wiederherstellen'), 'Admin: Bearbeiten-Formular + Versionen');
$rid = (int)hw_revs($aid, 'de')[1]['id'];
$r = req('/admin.php?tab=help&a=start&l=de&diff=' . $rid, $jE);
t(str_contains($r['body'], 'class="hw-diff"') && str_contains($r['body'], 'hw-add') && str_contains($r['body'], 'hw-del'), 'Admin: Diff-Ansicht');
$r = req('/admin.php?tab=help', $jP);
t(!str_contains($r['body'], 'name="files[]"') && !str_contains($r['body'], 'tab=help'), 'Admin → Hilfe-Wiki nicht ohne Recht');
$post = ['tab' => 'help', 'action' => 'hw_save', 'slug' => 'neu-web', 'lang' => 'ja', 'title' => '新しい記事', 'summary' => '', 'keywords' => '', 'body' => 'こんにちは **世界**', 'cat' => 'start', 'icon' => '🌸', 'sort' => '5', 'back_q' => 'a=neu-web&l=ja'];
$r = req('/admin.php', $jP, $post);
t($r['code'] === 403 && hw_article_row('neu-web') === null, 'Speichern ohne Recht → 403');
$r = req('/admin.php', $jE, $post, ['X-CSRF-Token: falsch']);
t($r['code'] === 403 && hw_article_row('neu-web') === null, 'Speichern mit falschem CSRF-Token → 403');
$r = req('/admin.php', $jE, $post);
t($r['code'] === 302 && str_contains($r['head'], 'tab=help&a=neu-web&l=ja') && hw_article_row('neu-web') !== null && hw_get('neu-web', 'ja')['text']['title'] === '新しい記事', 'Speichern mit Recht + CSRF → Weiterleitung zurück zum Artikel');
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_save', 'slug' => 'neu-web', 'lang' => 'ja', 'title' => '', 'body' => 'x']);
t($r['code'] === 302 && str_contains($r['head'], 'error='), 'Speichern ohne Titel → Fehlermeldung');
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_restore', 'rev_id' => (string)$rid, 'back_q' => 'a=start&l=de']);
t($r['code'] === 302 && count(hw_revs($aid, 'de')) === 4, 'Wiederherstellen per Formular');
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_cat_save', 'slug' => 'neucat', 'icon' => '🆕', 'sort' => '3', 'titles' => ['de' => 'Neu']]);
t($r['code'] === 302 && count(array_filter(hw_cats('de'), fn($c) => $c['slug'] === 'neucat')) === 1, 'Kategorie per Formular');
// Import per Upload (multipart, Dateipfade wie bei einer Ordnerauswahl)
$d = sys_get_temp_dir() . '/hwup-' . $tag; mkdir($d);
file_put_contents($d . '/i.json', json_encode(['categories' => [['id' => 'up', 'icon' => '⬆', 'title' => ['de' => 'Upload']]], 'articles' => [['id' => 'up1', 'cat' => 'up']]]));
file_put_contents($d . '/a.md', "---\ntitle: Hochgeladen\nsummary: s\nkeywords: k\n---\nInhalt");
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_import', 'files[0]' => new CURLFile($d . '/i.json', 'application/json', 'help/index.json'), 'files[1]' => new CURLFile($d . '/a.md', 'text/markdown', 'help/de/up1.md')], [], true);
t($r['code'] === 302 && str_contains(urldecode($r['head']), 'Import: 1 Kategorien, 1 Texte'), 'Import per Upload (multipart): ' . trim(substr(urldecode($r['head']), strpos(urldecode($r['head']), 'Location'), 160)));
t(hw_get('up1', 'de') && hw_get('up1', 'de')['text']['title'] === 'Hochgeladen' && hw_get('up1', 'de')['article']['cat'] === 'up', 'Import per Upload: Artikel + Kategorie da');
$r = req('/admin.php', $jP, ['tab' => 'help', 'action' => 'hw_import', 'files[0]' => new CURLFile($d . '/a.md', 'text/markdown', 'help/de/zzz.md')], [], true);
t($r['code'] === 403 && hw_article_row('zzz') === null, 'Import ohne Recht → 403');
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_import', 'x' => '1']);
t($r['code'] === 302 && str_contains($r['head'], 'error='), 'Import ohne Dateien → Hinweis');
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_delete_lang', 'id' => (string)hw_article_row('neu-web')['id'], 'lang' => 'ja']);
t($r['code'] === 302 && hw_get('neu-web', 'ja') === null, 'Sprachfassung löschen');
$r = req('/admin.php', $jE, ['tab' => 'help', 'action' => 'hw_delete', 'id' => (string)hw_article_row('neu-web')['id']]);
t($r['code'] === 302 && hw_article_row('neu-web') === null, 'Artikel löschen');
foreach (glob($d . '/*') as $f) unlink($f); rmdir($d);
w94b_done();
