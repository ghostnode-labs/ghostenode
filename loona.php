<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite der Besitzerin (Sylvie / Loona): Einstieg. Unterseiten über ?seite=<name>.
 * Inhalte in inc/data/loona/, Aussehen in assets/css/loona.css. Solange der Schalter „öffentlich“ aus ist, bekommen alle außer dem echten
 * Besitzerinnen-Konto dieselbe 404 wie bei einer Adresse, die es nicht gibt. Die Seite steht in keinem Menü und in keinem Register
 * (PAGE_IGNORE) und bindet weder das GhostNode-Menü noch die gemeinsame Fußzeile ein. Nie einen Klarnamen oder Kontonamen ausgeben.
 * <title>Sylvie / Loona</title>
 */
// Eigene Domain: der Merker kommt nur aus dem nginx-Block des Root-Scripts (FastCGI-Parameter), nie aus einem Kopf der Anfrage
if ((string)($_SERVER['GN_LOONA_DOMAIN'] ?? '') !== '') {
    require __DIR__ . '/inc/data/loona/domain.php';
    loona_domain_run();
    exit;
}
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/data/loona/seite.php';

auth_require_setup();
loona_run(current_user());
