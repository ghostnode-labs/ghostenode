<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 GhostStrip – geschlossene Schnittstelle NUR für den GhostNode-Discord-Bot (eigener Schlüssel, Bereich „strip“, signiert).
 * Logik und Sicherheit: inc/modules/strip.php (strip_bot_handle). Kein Teil der Web-API, der Social-API oder des Claude-Konnektors.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/strip.php';
strip_bot_endpoint();
