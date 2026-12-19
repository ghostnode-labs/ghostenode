<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 💬 GhostChat (Matrix) – Webseiten-Seite der optionalen Rolle „ghostnode matrix install“ (server/module/71-matrix.sh):
 *   - /.well-known/matrix/client und /.well-known/matrix/server auf der Hauptdomain (matrixwk.php, Rewrite in .htaccess), damit Konten
 *     @name:<domain> heißen, der Homeserver aber auf matrix.<domain> läuft (Matrix-Spezifikation: Client-Server-API „Server Discovery“ und
 *     Server-Server-API „Resolving server names“ – nur die Spezifikation gelesen, eigene Umsetzung).
 *   - server: nur bei eingeschalteter Föderation (sonst 404 – kein fremder Server findet uns); Delegation auf matrix.<domain>:443, darum
 *     braucht es nie Port 8448.
 * Quelle der Werte: Einstellungen „matrix_host“ und „matrix_federation“ (setzt nur tools/matrix-oidc.php ensure/remove, also das Root-Script).
 */

/** nur https://host (ohne Pfad, Abfrage, Port, Zugangsdaten) → kanonisch kleingeschrieben, sonst '' */
function mx_clean_url(string $u): string {
    $u = rtrim(trim($u), '/');
    if ($u === '' || strlen($u) > 200) return '';
    $p = parse_url($u);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['path']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
    return preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/i', $p['host']) ? 'https://' . strtolower($p['host']) : '';
}

/** Host des Homeservers (matrix.<domain>) oder '' (nicht eingerichtet / ungültig) */
function mx_host(): string {
    $h = function_exists('setting') ? (string)setting('matrix_host', '') : '';
    return preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $h) && strlen($h) <= 200 ? $h : '';
}

/** Antwort für /.well-known/matrix/{client|server} → Array (JSON) oder null (404) */
function mx_wellknown(string $kind): ?array {
    $h = mx_host();
    if ($h === '') return null;
    // 📞 io.element.voip.disable_fallback_ice: Element fragt nie, ob es den fremden STUN-Server turn.matrix.org benutzen darf
    // (Element Web v1.12.36 settings/controllers/FallbackIceServerController.ts) – Anrufe laufen nur über den eigenen TURN-Server
    if ($kind === 'client') {
        $c = ['m.homeserver' => ['base_url' => 'https://' . $h], 'io.element.voip' => ['disable_fallback_ice' => true]];
        // 🧩 GhostExtensions (MSC1957): eigener Integrations-Manager – nur wenn eingeschaltet (nie Scalar o. Ä. über diese Datei)
        $site = mx_clean_url((string)setting('matrix_ext_site', ''));
        if (setting('matrix_ext', '0') === '1' && $site !== '') {
            $c['m.integrations'] = ['managers' => [['api_url' => $site . '/_matrix/integrations/v1', 'ui_url' => $site . '/ghostext.php']]];
        }
        return $c;
    }
    if ($kind === 'server') return setting('matrix_federation', '0') === '1' ? ['m.server' => $h . ':443'] : null;
    return null;
}

/**
 * Darf eine Brücke (Bridge), ein Ankündigungs- oder sonstiger Bot diesen Matrix-Raum benutzen? DIE zentrale Prüfung für jeden künftigen
 * Brücken-/Bot-Code der Webseite: nein für alle 🔞-Räume und den 🔞-Space (inc/modules/chat18.php, auch nur angefragte), für ungültige IDs
 * und bei jedem Fehler (fail closed). Auf dem Server gilt dasselbe über /var/lib/ghostnode/matrix-ausschluss.json (Root-Script, mx_bridge_ok)
 * und das Zustands-Ereignis CH18_FLAG in jedem dieser Räume. Details: CHANGELOG-NSFW.md.
 */
function mx_bridge_allowed(string $roomId): bool {
    try {
        require_once __DIR__ . '/chat18.php';
        return ch18_bridge_allowed($roomId);
    } catch (Throwable $e) {
        error_log('matrix: Brücken-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return false;
    }
}

/**
 * 💬 Wer darf in GhostChat Räume/Spaces anlegen? (Besitzerin, 2026-12-14) → Teilmenge von $allowedSubs (Konten, die überhaupt chatten dürfen)
 * mit dem Recht chat.create. chat.create kommt nie automatisch über RootAdmin/Systemrollen (inc/core/roles.php ROLE_OWNER_TOGGLE_PERMS); die
 * Besitzerin hat es immer. Das Root-Script schreibt daraus die Erlaubt-Liste für das Synapse-Modul gn_raumrechte (fail closed: ohne Liste dürfen
 * nur gnsystem und Brücken-Konten). Fehler bei einem Konto → dieses Konto nicht (nie zu viel).
 */
function mx_creator_subs(array $allowedSubs): array {
    $out = [];
    foreach ($allowedSubs as $sub) {
        if (!preg_match('/^\d{1,12}$/', (string)$sub)) continue;
        try {
            $u = user_load((int)$sub);
            if ($u && in_array('chat.create', (array)($u['permissions'] ?? []), true)) $out[] = (string)(int)$sub;
        } catch (Throwable $e) { error_log('matrix: chat.create-Prüfung fehlgeschlagen – ' . $e->getMessage()); }
    }
    return $out;
}
