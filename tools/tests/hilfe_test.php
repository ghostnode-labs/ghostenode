<?php
/** Mitglieder-Anleitungen im öffentlichen Hilfe-Wiki, nur lokale Testdaten. */
require __DIR__ . '/_w94b.php';
require $root . '/inc/modules/hilfe.php';
$mkuser('mitglied', $mkrole([]));
w94b_server(['hilfe.php']);

$r = req('/hilfe.php');
t($r['code'] === 200 && str_contains($r['body'], 'id="anleitungen"'), 'Übersicht');
foreach (glob($root . '/docs/hilfe/de/*.md') as $path) {
    [$meta] = hw_front(file_get_contents($path));
    $name = basename($path, '.md');
    if (empty($meta["title"])) {
        t(!str_contains($r["body"], "hilfe.php?seite=" . $name) && req("/hilfe.php?seite=" . $name)["code"] === 404, "Ohne Dateikopf nicht öffentlich: " . $name);
        continue;
    }
    t(str_contains($r['body'], 'href="hilfe.php?seite=' . $name . '"')
        && str_contains($r['body'], e($meta['title'])) && str_contains($r['body'], e($meta['summary'])), 'Karte ' . $name);
}
$r = req('/hilfe.php?seite=ghostchat');
t($r['code'] === 200 && str_contains($r['body'], 'Was ist das?') && str_contains($r['body'], '<b>GhostChat</b>')
    && !str_contains($r['body'], 'summary:'), 'Einzelansicht mit Markdown ohne Dateikopf');
foreach (['unbekannt', '', '..%2Fghostchat', 'ghostchat.md', '%2Fghostchat', 'ghostchat%00'] as $name) {
    t(req('/hilfe.php?seite=' . $name)['code'] === 404, 'Ungültige Kennung ' . $name);
}
t(req('/hilfe.php?seite[]=ghostchat')['code'] === 404, 'Array abweisen');
$html = hw_md('<script>alert(1)</script> [Test](javascript:alert)', 'de', []);
t(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>') && !str_contains($html, 'href='), 'Kein Roh-HTML und keine aktiven Skriptlinks');
w94b_done();
