<?php
/**
 * Server-zu-Server-Schnittstelle für GhostSocials (Anmelde-Tor, Rechte, Zustand, Audit) – signiert (HMAC über den rohen JSON-Text), ohne Anmeldung.
 * Logik und Sicherheit: inc/modules/sozapi.php
 * <title>GhostSocials-API</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/sozapi.php';
sozapi_endpoint();
