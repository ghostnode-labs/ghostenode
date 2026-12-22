<?php
/** Mitglieder-Anleitungen im öffentlichen Hilfe-Wiki, nur lokale Testdaten. */
require __DIR__ . '/_w94b.php';
require $root . '/inc/modules/hilfe.php';
$mkuser('mitglied', $mkrole([]));
w94b_server(['hilfe.php']);

// Anleitung mit „schalter:“ im Dateikopf: aus → weder Liste noch Direktaufruf; an → wie jede andere
$off = req('/hilfe.php');
t(!str_contains($off['body'], 'seite=ghostcommunity-chat"') && req('/hilfe.php?seite=ghostcommunity-chat')['code'] === 404 && req('/hilfe.php?q=Handy+verloren+Sicherheitsnummer')['code'] === 200
    && !str_contains(req('/hilfe.php?q=Handy+verloren+Sicherheitsnummer')['body'], 'ghostcommunity-chat"'), 'Schalter aus → Browser-Chat-Anleitung nicht in Liste, Suche, Direktaufruf 404');
set_setting('gchat_enabled', '1');
$r = req('/hilfe.php');
t($r['code'] === 200 && str_contains($r['body'], 'id="anleitungen"'), 'Übersicht');
t(req('/hilfe.php?seite=ghostcommunity-chat')['code'] === 200, 'Schalter an → Browser-Chat-Anleitung da');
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
