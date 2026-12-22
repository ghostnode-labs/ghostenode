<?php
/**
 * Admin → 🖥 Server: Karte „☁ Cloud-Kopie der Backups“ – nur Anzeige, keine Aktionen. Daten: status.json → „cloud“
 * (der Root-Agent liest /etc/ghostnode/cloud.d/<ziel>.conf – ohne Geheimnisse – und /var/lib/ghostnode/cloud.d/<ziel>.status;
 * rclone.conf liest er nie). Ab 9.6 mehrere Ziele („targets“); ältere Agents schicken nur die Einzelfelder → ein Ziel „1“.
 * Einrichten und Ändern gehen ausschließlich über „ghostnode cloud …“ auf dem Server (Zugang mit Tokens bleibt dort, nur root).
 * Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php).
 */
const CLOUD_CARD_TYPES = ['drive' => 'Google Drive', 'onedrive' => 'OneDrive', 'dropbox' => 'Dropbox', 's3' => 'S3-kompatibel',
    'b2' => 'Backblaze B2', 'sftp' => 'SFTP (z. B. Hetzner Storage Box)', 'webdav' => 'WebDAV', 'pcloud' => 'pCloud', 'box' => 'Box'];
const CLOUD_CARD_MAX_AGE = 172800;   // wie „ghostnode check“: Warnung, wenn der letzte Erfolg älter als 2 Tage ist
const CLOUD_CARD_MAX_TARGETS = 20;
/** 💾 Backup-Bereich: Aufträge je Cloud-Ziel an den Root-Agent (Agent und Root-Script prüfen Namen und Ziel noch einmal selbst) */
const SV_CLOUD_ACTIONS = ['cloud_test', 'cloud_upload', 'cloud_toggle', 'cloud_list', 'cloud_add', 'cloud_edit', 'cloud_remove', 'cloud_wipe'];
/** Schlüssel=Wert-Angaben je Auftrag (gleiche Regeln wie CLOUD_CHECKS im Agent und cloud_valid/cloud_new im Root-Script) */
const SV_CLOUD_ADD_KEYS = ['sftp' => [['host', 'user', 'port', 'dir', 'keep', 'bw'], ['host', 'user', 'dir', 'keep']],
                           's3' => [['endpoint', 'region', 'dir', 'keep', 'bw', 'lock'], ['endpoint', 'dir', 'keep']]];
const SV_CLOUD_EDIT_KEYS = ['dir', 'keep', 'bw', 'lock', 'an'];
/** Name eines Ziels – gleiche Regel wie cloud_name_ok im Root-Script und CLOUD_NAME_RE im Agent */
const CLOUD_NAME_RX = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/';

/** Ein Ziel aus status.json säubern (nur bekannte Felder, Zahlen als int, Texte gekürzt). */
function sv_cloud_target(array $t, string $fallbackName = '1'): array {
    $int = fn($v) => is_int($v) && $v >= 0 ? $v : null;
    $name = (string)($t['name'] ?? $fallbackName);
    $type = (string)($t['type'] ?? '');
    $last = is_array($t['last'] ?? null) ? $t['last'] : null;
    return [
        'name' => preg_match(CLOUD_NAME_RX, $name) ? $name : '?',
        'enabled' => !empty($t['enabled']),
        'type' => preg_match('/^[a-z0-9_-]{1,32}$/', $type) ? $type : '',
        'remote' => mb_substr((string)($t['remote'] ?? ''), 0, 64), 'dir' => mb_substr((string)($t['dir'] ?? ''), 0, 200),
        'keep' => $int($t['keep'] ?? null), 'lock_days' => $int($t['lock_days'] ?? null) ?? 0,
        'last' => $last, 'rc' => $last ? $int($last['rc'] ?? null) : null, 'time' => $last ? ($int($last['time'] ?? null) ?? 0) : 0,
        'msg' => $last ? mb_substr((string)($last['msg'] ?? ''), 0, 300) : '',
        'ok_time' => $int($t['ok_time'] ?? null) ?? 0, 'count' => $int($t['count'] ?? null), 'total' => $int($t['total'] ?? null),
        'client' => in_array($t['client'] ?? '', ['eigen', 'standard'], true) ? $t['client'] : '',
        // 💾 nur zur Anzeige (Storage Box-Anleitung, Vergleich mit den lokalen Archiven) – keine Geheimnisse
        'host' => is_string($t['host'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}(:[0-9]{1,5})?$/', $t['host']) ? $t['host'] : '',
        'user' => is_string($t['user'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $t['user']) ? $t['user'] : '',
        'port' => is_int($t['port'] ?? null) && $t['port'] > 0 && $t['port'] < 65536 ? $t['port'] : null,
        'bwlimit' => is_string($t['bwlimit'] ?? null) && preg_match('/^[0-9.:KMG]{0,40}$/', $t['bwlimit']) ? $t['bwlimit'] : '',
        'pubkey' => is_string($t['pubkey'] ?? null) && preg_match('#^ssh-ed25519 [A-Za-z0-9+/]{68} [A-Za-z0-9._@-]{1,80}$#', $t['pubkey']) ? $t['pubkey'] : '',
        'listing' => sv_cloud_listing($t['listing'] ?? null),
    ];
}
/** letzte „cloud liste NAME“ → ['time' => int, 'files' => [[name, size, time]…]] oder null */
function sv_cloud_listing($l): ?array {
    if (!is_array($l) || !is_int($l['time'] ?? null) || !is_array($l['files'] ?? null)) return null;
    $f = [];
    foreach (array_slice($l['files'], 0, 200) as $x) {
        if (!is_array($x) || !is_string($x['name'] ?? null) || !preg_match('/^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar\.age$/', $x['name'])) continue;
        $f[] = ['name' => $x['name'], 'size' => is_int($x['size'] ?? null) && $x['size'] >= 0 ? $x['size'] : 0,
            'time' => is_string($x['time'] ?? null) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $x['time']) ? $x['time'] : ''];
    }
    return ['time' => $l['time'], 'files' => $f];
}
/** ein Wert einer Cloud-Angabe gültig? (wie CLOUD_CHECKS im Agent) */
function sv_cloud_val_ok(string $k, string $v): bool {
    $host = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/';
    switch ($k) {
        case 'host': return (bool)preg_match($host, $v) && !str_contains($v, '..');
        case 'user': return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $v);
        case 'port': return (bool)preg_match('/^[1-9][0-9]{0,4}$/', $v) && (int)$v <= 65535;
        case 'dir': return (bool)preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}$#', $v) && !str_contains('/' . $v . '/', '/../') && !str_contains('/' . $v . '/', '/./') && !str_ends_with($v, '/') && !str_contains($v, '//');
        case 'keep': return (bool)preg_match('/^[1-9][0-9]{0,2}$/', $v) && (int)$v <= 365;
        case 'bw': return (bool)preg_match('/^(-|[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?(:[0-9]{1,6}(\.[0-9]{1,3})?[KMG]?)?)$/', $v);
        case 'lock': return (bool)preg_match('/^(0|[1-9][0-9]{0,3})$/', $v) && (int)$v <= 3650;
        case 'endpoint': return (bool)preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?::[1-9][0-9]{0,4})?$/', $v) && !str_contains($v, '..');
        case 'region': return (bool)preg_match('/^(-|[a-z0-9][a-z0-9-]{0,39})$/', $v);
        case 'an': return $v === '0' || $v === '1';
    }
    return false;
}
/** „k=v k=v“ → Liste oder null (unbekannt, doppelt, ungültig) */
function sv_cloud_kv(array $tokens, array $allowed): ?array {
    $o = [];
    foreach ($tokens as $t) {
        $p = strpos($t, '=');
        if ($p === false) return null;
        $k = substr($t, 0, $p); $v = substr($t, $p + 1);
        if (!in_array($k, $allowed, true) || isset($o[$k]) || !sv_cloud_val_ok($k, $v)) return null;
        $o[$k] = $v;
    }
    return $o;
}

/** Ziele aus status.json → „cloud“ (gesäubert, höchstens CLOUD_CARD_MAX_TARGETS); vor 9.6 ein Ziel „1“ aus den Einzelfeldern */
function sv_cloud_targets(?array $c): array {
    if (!$c) return [];
    $raw = is_array($c['targets'] ?? null) ? $c['targets'] : (!empty($c['configured']) ? [$c] : []);
    $out = [];
    foreach (array_slice($raw, 0, CLOUD_CARD_MAX_TARGETS) as $t) if (is_array($t)) $out[] = sv_cloud_target($t);
    return $out;
}
/** Namen der Ziele, die der Agent meldet – nur diese dürfen in Aufträgen stehen */
function sv_cloud_names(?array $c): array {
    return array_values(array_unique(array_filter(array_column(sv_cloud_targets($c), 'name'), fn($n) => (bool)preg_match(CLOUD_NAME_RX, (string)$n))));
}
/** Argument eines Cloud-Auftrags: „NAME“ (test/upload) bzw. „NAME an|aus“ (toggle) – NAME muss ein gemeldetes Ziel sein */
function sv_cloud_arg_ok(string $action, string $arg, array $names): bool {
    if ($action === 'cloud_toggle') {
        if (!preg_match('/^([A-Za-z0-9][A-Za-z0-9_-]{0,31}) (an|aus)$/', $arg, $m)) return false;
        $name = $m[1];
    } elseif ($action === 'cloud_test' || $action === 'cloud_upload' || $action === 'cloud_list') {
        if (!preg_match(CLOUD_NAME_RX, $arg)) return false;
        $name = $arg;
    } elseif ($action === 'cloud_wipe') {
        return $arg === 'alle';
    } elseif ($action === 'cloud_remove') {
        $p = explode(' ', $arg);
        if (count($p) > 2 || !preg_match(CLOUD_NAME_RX, $p[0]) || (isset($p[1]) && $p[1] !== 'zugang')) return false;
        $name = $p[0];
    } elseif ($action === 'cloud_edit') {
        $p = explode(' ', $arg);
        if (count($p) < 2 || !preg_match(CLOUD_NAME_RX, $p[0]) || !sv_cloud_kv(array_slice($p, 1), SV_CLOUD_EDIT_KEYS)) return false;
        $name = $p[0];
    } elseif ($action === 'cloud_add') {   // neues Ziel: Name darf es noch nicht geben
        $p = explode(' ', $arg);
        if (count($p) < 4 || !preg_match(CLOUD_NAME_RX, $p[0]) || in_array($p[0], $names, true) || !isset(SV_CLOUD_ADD_KEYS[$p[1]])) return false;
        [$allowed, $need] = SV_CLOUD_ADD_KEYS[$p[1]];
        $o = sv_cloud_kv(array_slice($p, 2), $allowed);
        return $o !== null && !array_diff($need, array_keys($o));
    } else return false;
    return in_array($name, $names, true);
}

function sv_cloud_card(?array $c, ?int $now = null, string $size = 'm'): string {
    if (!$c) return '';   // alter Agent ohne Cloud-Angaben
    $now = $now ?? time();
    $when = fn(int $t) => $t > 0 ? e(date('d.m.Y H:i', $t)) : 'noch nie';
    $h = '<style>.sv-cloud{grid-column:span 2;min-width:0}.sv-cloud.sz-xl{grid-column:1/-1}@media (max-width:760px){.sv-cloud{grid-column:auto}}'
        . '.sv-cloud .sv-t th{text-align:left;color:var(--text-muted);font-size:.78rem;padding:4px}</style>'
        . '<div class="panel sv-cloud sz-' . $size . '"><div class="panel-title"><span>// ' . gn_img('ghostcloud', 22) . ' Cloud-Kopie der Backups</span>';
    $targets = sv_cloud_targets($c);   // vor 9.6: ein Ziel
    if (empty($c['configured']) || !$targets) {
        return $h . '</div><p class="muted">Nicht eingerichtet.</p>'
            . '<p class="muted small">Zweite, verschlüsselte Kopie der täglichen Backups in Google Drive, OneDrive, Dropbox, S3/B2 oder eine Storage Box – auch in mehrere Ziele gleichzeitig. Auf dem Server: <code>ghostnode cloud einrichten</code></p></div>';
    }
    $on = count(array_filter($targets, fn($t) => $t['enabled']));
    $h .= '<span class="' . ($on ? 'sv-ok' : 'sv-bad') . '">' . ($on ? '● an' : '● aus') . '</span></div>';
    $h .= '<p class="muted small">' . $on . ' von ' . count($targets) . ' Zielen an</p>';
    $h .= '<div class="sv-p-scroll"><table class="sv-t sv-cloud-t"><thead><tr><th scope="col">Ziel</th><th scope="col">Typ</th><th scope="col">Zustand</th>'
        . '<th scope="col">Letzter Erfolg</th><th scope="col">Anzahl</th><th scope="col">Größe</th></tr></thead><tbody>';
    $warn = []; $s3 = [];
    foreach ($targets as $t) {
        $label = CLOUD_CARD_TYPES[$t['type']] ?? ($t['type'] !== '' ? $t['type'] : '?');
        $stale = $t['enabled'] && ($t['ok_time'] === 0 || $now - $t['ok_time'] > CLOUD_CARD_MAX_AGE);
        if (!$t['enabled']) $st = ['● aus', 'muted'];
        elseif ($t['last'] === null) $st = ['● an · noch keiner', 'sv-warn'];
        elseif ($t['rc'] === 0) $st = ['● an · ok', 'sv-ok'];
        elseif ($t['rc'] === 2) $st = ['● an · abgelehnt', 'sv-bad'];
        else $st = ['● an · Fehler', 'sv-bad'];
        $h .= '<tr><td><b>' . e($t['name']) . '</b><br><code class="small">' . e($t['remote'] . ':' . $t['dir']) . '</code></td>'
            . '<td>' . e($label) . ($t['lock_days'] > 0 ? '<br><span class="muted small">Object Lock ' . $t['lock_days'] . ' Tage</span>' : '') . '</td>'
            . '<td class="' . $st[1] . '">' . $st[0] . ($t['time'] > 0 ? '<br><span class="muted small">' . $when($t['time']) . '</span>' : '') . '</td>'
            . '<td' . ($stale ? ' class="sv-warn"' : '') . '>' . $when($t['ok_time']) . '</td>'
            . '<td>' . ($t['count'] !== null ? $t['count'] . ($t['keep'] !== null ? ' / ' . $t['keep'] : '') : '–') . '</td>'
            . '<td>' . ($t['total'] !== null ? e(sv_bytes((float)$t['total'])) : '–') . '</td></tr>';
        $who = '<b>' . e($t['name']) . '</b>: ';   // Name und Text getrennt, damit das Wörterbuch den Text übersetzen kann
        if ($t['enabled'] && $t['rc'] !== null && $t['rc'] !== 0 && $t['msg'] !== '') $warn[] = $who . '<span>' . e($t['msg']) . '</span>';
        if ($stale) $warn[] = $who . 'Seit mehr als 2 Tagen keine erfolgreiche Cloud-Kopie – auf dem Server prüfen: <code>ghostnode cloud test ' . e($t['name']) . '</code>';
        if ($t['client'] === 'standard') $warn[] = $who . 'Google Drive nutzt die Standard-client_id von rclone – sie wird 2026 abgeschaltet. Eigenen Client anlegen (Desktop-App, Bereich drive.file), dann: <code>ghostnode cloud einrichten ' . e($t['name']) . '</code>';
        if (in_array($t['type'], ['s3', 'b2'], true)) $s3[] = $t;
    }
    $h .= '</tbody></table></div>';
    if ($on && empty($c['rclone'])) $warn[] = 'rclone fehlt auf dem Server – <code>ghostnode update</code>';
    foreach ($warn as $w) $h .= '<p class="sv-warn small" role="alert">' . gn_ui('warnung') . ' ' . $w . '</p>';
    if ($s3) {
        $without = array_filter($s3, fn($t) => $t['lock_days'] === 0);
        $h .= $without
            ? '<p class="muted small">Tipp für S3: Object Lock im Bucket (beim Anlegen einschalten) schützt die Backups auch bei gestohlenem Zugang, alte Versionen räumt eine Lebenszyklus-Regel im Bucket auf. Sperrtage eintragen: <code>ghostnode cloud einrichten ' . e(reset($without)['name']) . '</code></p>'
            : '<p class="muted small">Object Lock aktiv – ältere Backups werden erst nach Ablauf der Sperrtage gelöscht.</p>';
    }
    $h .= '<p class="muted small">Nur verschlüsselte Backups (.tar.age) verlassen den Server. Auf dem Server: <code>ghostnode cloud ziele|status|test|jetzt|liste|an|aus [NAME]</code> – Test, Hochladen, An/Aus, Liste, Bearbeiten, Entfernen und neue Ziele (Storage Box, S3) auch im Bereich <a href="admin.php?tab=backup">Backup</a>.</p>';
    return $h . '</div>';
}
