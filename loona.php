<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite der Besitzerin (Sylvie / Loona): Einstieg. Unterseiten über ?seite=<name>, Stil/Skript/Bilder über ?datei=<name>.
 * Inhalte, Stil und Bilder in inc/data/loona/ (vom Webserver gesperrt). Unter dieser Adresse sieht die Seite nur das echte
 * Besitzerinnen-Konto; alle anderen bekommen immer dieselbe Antwort wie bei einer Adresse, die es nicht gibt (go.php). Der Schalter
 * „öffentlich“ gilt nur für die eigene Domain. Die Seite steht in keinem Menü und in keinem Register (PAGE_IGNORE) und bindet weder
 * das GhostNode-Menü noch die gemeinsame Fußzeile ein. Nie einen Klarnamen oder Kontonamen ausgeben.
 * <title>Sylvie / Loona</title>
 */
// Eigene Domain: der Merker kommt nur aus dem nginx-Block des Root-Scripts (FastCGI-Parameter), nie aus einem Kopf der Anfrage
if ((string)($_SERVER['GN_LOONA_DOMAIN'] ?? '') !== '') {
    require __DIR__ . '/inc/data/loona/domain.php';
    loona_domain_run();
    exit;
}
require_once __DIR__ . '/inc/data/loona/seite.php';
// Bis feststeht, wer fragt, verhält sich die Anfrage wie eine an go.php (ErrorDocument für fehlende Adressen): Menü-, Sicherheits- und
// Sitzungsteile entscheiden schon beim Laden. Wartung, IP-Sperre usw. prüft auth_require_setup erst danach – nur für die Besitzerin.
$lo_echt = loona_als_fehlend();
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';

if (loona_kandidatin()) {
    [$_SERVER, $_GET, $_POST, $_REQUEST] = $lo_echt;   // ab hier die echte Anfrage (Sperre nach Leerlauf usw. sehen auch POST)
    $lo_u = current_user();
    if (loona_besitzerin($lo_u)) {
        auth_require_setup();
        loona_run($lo_u);
        exit;
    }
    loona_als_fehlend();
}
require __DIR__ . '/go.php';
