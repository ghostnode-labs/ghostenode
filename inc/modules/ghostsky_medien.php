<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia → GhostSky: Skript für den Knopf „In GhostSky posten“. Nur für Personen mit Zugang (gsw_may) UND einem Konto, das schreiben
 * darf – sonst '' (kein Hinweis im HTML, das Skript selbst kommt nur über ghostsky.php?datei=medien hinter derselben Prüfung).
 * Das Bild-Recht je Beitrag ist der Beleg des Webhook-Senders; der Server prüft beim Übernehmen alles frisch.
 */
function gsw_medien_html(?array $u, bool $nsfw): string {
    try {
        require_once __DIR__ . '/ghostsky_web.php';
        if (!gsw_may($u)) return '';
        require_once __DIR__ . '/ghostsky_write.php';
        $acc = gsw_account((int)$u['id']);
        if (!$acc || !atpc_mode((int)$u['id'], $acc)['write'] || gsw_write_blocked()) return '';
        return '<script src="ghostsky.php?datei=medien&amp;v=' . gsw_datei_stand('medien') . '" data-nsfw="' . ($nsfw ? '1' : '') . '"></script>';
    } catch (Throwable $e) { error_log('ghostsky (medien): ' . get_class($e)); return ''; }
}
