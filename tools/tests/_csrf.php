<?php
/**
 * 9.4: Testhilfe – CSRF-Kopf für Anfragen mit einer Cookie-Datei (curl). Das Token ist an die Sitzungs-ID gebunden
 * (inc/core/websec.php, Schlüssel im Wegwerf-Datenordner des Tests), daher kann der Test es selbst berechnen.
 */
function test_csrf_hdr(string $jar): array {
    if ($jar === '' || !is_file($jar)) return [];
    $sid = '';
    foreach ((array)@file($jar) as $l) {
        $p = explode("\t", trim((string)$l));
        if (count($p) >= 7 && in_array($p[5], ['GHOSTNODE', '__Host-GHOSTNODE'], true)) $sid = $p[6];
    }
    return $sid === '' ? [] : ['X-CSRF-Token: ' . csrf_token_for($sid)];
}
