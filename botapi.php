<?php
/**
 * Schnittstelle für den GhostNode-Discord-Bot (Kalender, Countdowns, Übernahme geplanter Nachrichten) – signiert, ohne Anmeldung.
 * Logik und Sicherheit: inc/modules/botapi.php
 * <title>Bot-API</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/botapi.php';
botapi_endpoint();
