<?php
/**
 * 9.3: Statische Fehlerseiten errors/{400,401,403,404,408,413,429,500,502,503,504}.html erzeugen (reines HTML, Inline-CSS, kein PHP, keine externen Dateien).
 * Sie werden von nginx/Apache ausgeliefert, auch wenn PHP oder der Webserver dahinter nicht antwortet.
 * Aufruf: php tools/build-static-errors.php   (danach die Dateien einchecken; Änderungen am Aussehen gehören nach inc/core/errors.php)
 */
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/inc/core/errors.php';
@mkdir(APP_ROOT . '/errors', 0755, true);
foreach ([400, 401, 403, 404, 408, 413, 429, 500, 502, 503, 504] as $c) {
    $html = error_page_html($c, ['static' => true, 'login' => $c === 401]);
    file_put_contents(APP_ROOT . '/errors/' . $c . '.html', $html);
    echo "errors/$c.html (" . strlen($html) . " Byte)\n";
}
