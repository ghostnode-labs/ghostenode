<?php
/**
 * 9.4 Offene Dokumentation der Web-API samt Spielwiese (api.php).
 *
 * EIN Verzeichnis aller öffentlich dokumentierten Endpunkte: die Tabelle auf api.php, die Beschreibung der Parameter und die Spielwiese im Browser
 * lesen alle aus wad_endpoints(). Aufgenommen sind nur öffentliche und kontobezogene Endpunkte (mit Schlüssel-Recht „read“, „community“,
 * „presence“). NIE öffentlich dokumentiert und nie in der Spielwiese: Admin-Endpunkte (admin/…, Recht „admin“ – Ausnahme: wad_admin_endpoints() nur für
 * angemeldete Admins), Sprach-Dienst (voice/…), Dienst-Aufrufe
 * mit Signatur und alles, was Geheimnisse berührt. Beispiele enthalten nur erfundene Werte.
 *
 * Eintrag: m = Methode, p = Pfad, scope = nötiges Schlüssel-Recht ('' = öffentlich), sum = Beschreibung (HTML), params = Liste,
 *          res = Beispielantwort, write = true bei Endpunkten, die etwas anlegen/ändern (Spielwiese fragt vorher nach).
 * Parameter: [Name, Ort (query|body), Typ, Pflicht, Beschreibung, Beispiel]
 */
function wad_endpoints(): array {
    $lim = fn(string $d, int $max = 100) => ['limit', 'query', 'int', false, $d . ' (1–' . $max . ')', ''];
    return [
        ['m' => 'GET', 'p' => 'status', 'scope' => '', 'sum' => 'Dienst-Status; zeigt, ob der Schlüssel erkannt wurde', 'params' => [],
         'res' => '{"ok":true,"service":"ghostnode-web-api","version":1,"time":1764240000,"authed":false,"docs":"api.php"}'],
        ['m' => 'GET', 'p' => 'versions', 'scope' => '', 'sum' => 'VRC-Nexus-Versionen mit Downloads', 'params' => [$lim('Anzahl', 100)],
         'res' => '{"items":[{"version":"11.2.0","date":"2026-11-28T10:00:00Z","url":"https://github.com/…","downloads":[{"name":"…","url":"https://…","size":123456}]}]}'],
        ['m' => 'GET', 'p' => 'versions/latest', 'scope' => '', 'sum' => 'Neueste VRC-Nexus-Version', 'params' => [],
         'res' => '{"version":"11.2.0","date":"2026-11-28T10:00:00Z","url":"https://github.com/…","downloads":[…]}'],
        ['m' => 'GET', 'p' => 'news', 'scope' => '', 'sum' => 'Offizielle VRChat-News', 'params' => [
            ['kind', 'query', 'string', false, 'patch, dev, security, creator oder news', 'patch'], ['limit', 'query', 'int', false, 'Anzahl (1–30)', '5']],
         'res' => '{"items":[{"title":"…","kind":"patch","url":"https://…"}]}'],
        ['m' => 'GET', 'p' => 'reddit/subs', 'scope' => '', 'sum' => 'Subreddits von Nexus Pulse (nur jugendfreie)', 'params' => [], 'res' => '{"subs":[{"key":"vrchat","name":"VRChat"}]}'],
        ['m' => 'GET', 'p' => 'reddit', 'scope' => '', 'sum' => 'Neue Beiträge eines Subreddits (nur jugendfrei, alle 10 Minuten aktualisiert)', 'params' => [
            ['sub', 'query', 'string', false, 'Schlüssel aus <code>reddit/subs</code> (Standard: der erste)', 'vrchat'], ['limit', 'query', 'int', false, 'Anzahl (1–30)', '10']],
         'res' => '{"sub":"vrchat","items":[{"id":"reddit:t3_abc123","title":"…","url":"https://www.reddit.com/…","author":"…","ts":1764240000}]}'],
        ['m' => 'GET', 'p' => 'bot/feed', 'scope' => '', 'sum' => 'Für Bots: Versionen, Störungen und VRChat-News in einer Liste – siehe <a href="#bots">Bots</a>', 'params' => [
            ['since', 'query', 'int', false, 'Nur Neueres als dieser Unix-Zeitpunkt (<code>next_since</code> der letzten Antwort)', '0'],
            ['types', 'query', 'string', false, 'Kommagetrennt: release, incident, resolved, news', 'release,incident'], ['limit', 'query', 'int', false, 'Anzahl (1–50)', '10'],
            ['format', 'query', 'string', false, '<code>discord</code> = fertige Webhook-Nachricht', '']],
         'res' => '{"items":[{"type":"release","id":"release:8.0.8","time":1764240000,"title":"VRC Nexus 8.0.8","url":"https://…"}],"next_since":1764240000}'],
        ['m' => 'GET', 'p' => 'market', 'scope' => '', 'sum' => 'Plugin-Katalog des Marktplatzes', 'params' => [], 'res' => '{"plugins":[{"id":"…","name":"…"}]}'],
        ['m' => 'GET', 'p' => 'me', 'scope' => 'read', 'sum' => 'Wem der Schlüssel gehört', 'params' => [], 'res' => '{"id":3,"name":"Luna","username":"luna","role_id":2,"scopes":["read"],"admin":false}'],
        ['m' => 'GET', 'p' => 'pages', 'scope' => 'read', 'sum' => 'Seiten des Dashboards, die das Konto sehen darf', 'params' => [], 'res' => '{"items":[{"title":"Kalender","url":"calendar.php"}]}'],
        ['m' => 'GET', 'p' => 'calendar', 'scope' => 'read', 'sum' => 'Termine und Countdowns der nächsten Tage', 'params' => [['days', 'query', 'int', false, 'Tage voraus (1–90, Standard 30)', '7']],
         'res' => '{"items":[{"title":"Stammtisch","start":"2026-12-01T19:00:00+01:00","end":"","all_day":false,"kind":"events","location":""}]}'],
        ['m' => 'GET', 'p' => 'community/feed', 'scope' => 'community', 'sum' => 'Nexus-Community (nur SFW)', 'params' => [
            ['q', 'query', 'string', false, 'Suchtext', ''], ['tag', 'query', 'string', false, 'Hashtag ohne #', 'vrchat'], ['author', 'query', 'string', false, 'Name der Autorin / des Autors', ''],
            ['before', 'query', 'int', false, 'Nur Beiträge mit kleinerer ID (für „weiter“)', '']],
         'res' => '{"items":[{"id":12,"text":"…","tags":["vrchat"]}]}'],
        ['m' => 'GET', 'p' => 'community/trends', 'scope' => 'community', 'sum' => 'Hashtags, meistbeachtete Beiträge und aktive Leute (7 Tage)', 'params' => [], 'res' => '{"tags":[{"tag":"vrchat","n":4}]}'],
        ['m' => 'POST', 'p' => 'community/post', 'scope' => 'community', 'write' => true, 'sum' => 'Beitrag posten – normaler Community-Beitrag mit denselben Regeln und Melde-Werkzeugen', 'params' => [
            ['text', 'body', 'string', true, 'Beitragstext', 'Hallo aus meinem Bot! #VRChat'], ['parent', 'body', 'int', false, 'ID eines Beitrags, auf den geantwortet wird', '0']],
         'res' => '{"post":{"id":13,"text":"…"},"msg":"Gepostet."}'],
        ['m' => 'GET', 'p' => 'presence', 'scope' => 'presence', 'sum' => 'Foren-Kopplung: Name und nur die freigegebenen Profil-Felder; <code>online</code>/<code>vrchat</code> = <code>null</code> heißt „nicht freigegeben“', 'params' => [],
         'res' => '{"id":3,"name":"Luna","profile_url":"https://…/u/luna","online":true,"vrchat":{"name":"Luna"}}'],
        ['m' => 'POST', 'p' => 'presence/batch', 'scope' => '', 'sum' => 'Wie <code>presence</code> für viele verbundene Konten auf einmal; braucht keinen API-Schlüssel, sondern die <code>gno_…</code>-Token aus „Mit GhostID anmelden“ (ungültige/widerrufene → <code>null</code>)', 'params' => [
            ['tokens', 'body', 'json', true, 'Liste von Token, höchstens 100', '["gno_…"]']],
         'res' => '{"items":[{"id":3,"online":false},null]}'],
    ];
}

/**
 * Admin-Endpunkte für das iCUE-Widget „GhostNode Admin“ (Corsair Xeneon Edge, AdminTools-Repo edge/): NICHT im öffentlichen Verzeichnis
 * und nie in der Spielwiese – api.php zeigt sie nur angemeldeten Konten mit admin.access. Gleiches Format wie wad_endpoints().
 */
function wad_admin_endpoints(): array {
    return [
        ['m' => 'GET', 'p' => 'admin/safety', 'scope' => 'admin', 'sum' => 'Schutzschalter: Not-Aus, Wartungsmodus und letztes Backup (<code>ok</code> = keine Backup-Warnung der Stufe „Problem“). '
            . '<code>can_panic</code> ist nur <code>true</code>, wenn der Schlüssel zusätzlich das Recht <span class="sc">admin.panic</span> hat. Braucht ein Konto mit admin.access.', 'params' => [],
         'res' => '{"panic":false,"maintenance":false,"backup":{"time":"2026-12-18T03:17:42+01:00","ok":true},"can_panic":false}'],
        ['m' => 'POST', 'p' => 'admin/panic', 'scope' => 'admin.panic', 'write' => true, 'sum' => '🛑 Not-Aus <b>einschalten</b> – derselbe Schalter wie in der Zentrale und der Admin-App (18+ überall aus, Bot sofort benachrichtigt). '
            . 'Nur genau <code>{"on":true}</code>; <code>{"on":false}</code> → 403 (aufheben nur in der Zentrale mit 2FA), alles andere → 400. Wiederholt = ohne Wirkung (<code>already:true</code>). '
            . 'Höchstens ' . WA_PANIC_RATE . ' Aufrufe/min je Schlüssel; jeder Aufruf steht im Audit-Log (Schlüssel-Nummer, Konto, IP). Das Recht <span class="sc">admin.panic</span> vergibt nur die Besitzerin in der Zentrale.', 'params' => [
            ['on', 'body', 'bool', true, 'Immer <code>true</code>', 'true']],
         'res' => '{"ok":true,"panic":true,"already":false,"pushed":true,"message":"🛑 Not-Aus: 18+ ist überall aus."}'],
    ];
}

/** Pfade, die nie dokumentiert werden dürfen (Schutz: Test prüft, dass kein Katalog-Eintrag so beginnt) */
const WAD_FORBIDDEN_PREFIX = ['admin', 'voice'];

/** Kurzform für die Spielwiese (nur, was der Browser braucht) */
function wad_playground(): array {
    return array_map(fn($e) => ['m' => $e['m'], 'p' => $e['p'], 'scope' => $e['scope'], 'write' => !empty($e['write']),
        'params' => array_map(fn($p) => ['name' => $p[0], 'in' => $p[1], 'type' => $p[2], 'req' => $p[3], 'ex' => $p[5], 'desc' => strip_tags($p[4])], $e['params'])], wad_endpoints());
}

/** curl-Befehl für eine Anfrage (die Spielwiese baut dasselbe im Browser; hier für Tests und Beispiele) – Schlüssel nur als Umgebungsvariable */
function wad_curl(string $base, string $method, string $path, array $query = [], ?string $body = null, bool $auth = false): string {
    $url = $base . '?r=' . rawurlencode($path);
    foreach ($query as $k => $v) if ($v !== '' && $v !== null) $url .= '&' . rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
    $c = 'curl' . ($method !== 'GET' ? ' -X ' . $method : '');
    if ($auth) $c .= ' -H "Authorization: Bearer $GN_KEY"';
    if ($body !== null) $c .= " -H \"Content-Type: application/json\" -d '" . str_replace("'", "'\\''", $body) . "'";
    return $c . ' "' . $url . '"';
}
