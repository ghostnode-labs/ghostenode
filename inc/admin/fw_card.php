<?php
require_once __DIR__ . '/system_pages.php';   // Rücksprung auf die richtige Seite (zs_tab_fields)
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🧱 Firewall“ (9.8) – freigegebene Ports anzeigen, Ports freigeben/schließen, Pelican-Automatik an/aus.
 * Daten: status.json → „firewall“ (der Agent liest /var/lib/ghostnode/firewall.json, das „ghostnode firewall …“ schreibt).
 * Aufträge nur über den Server-Agent (fw_open, fw_close, fw_pelican) mit denselben Regeln wie alle verändernden Aufträge
 * (RootAdmin, ggf. Passwort + 2FA und Server-Code). Die Argumente werden hier, im Agent (Python) und im Root-Script (bash) geprüft.
 * Geschützte Ports (SSH, 80, 443, Mail, TURN, FTPS, Wings, eigener Mumble) lehnt das Root-Script immer ab – hier nur als freundlicher Vorab-Hinweis.
 */
const FW_CARD_PRESETS = [   // Vorlagen füllen nur das Formular (eigene Zusammenstellung der üblichen Standard-Ports)
    ['Minecraft Java', '25565', 'tcp'], ['Minecraft Bedrock', '19132', 'udp'], ['Valheim', '2456-2458', 'udp'], ['Palworld', '8211', 'udp'],
    ['Terraria', '7777', 'tcp'], ['Rust', '28015-28016', 'beide'], ['Satisfactory', '7777/udp, 15000/udp, 15777/udp', 'udp'],
    ['Mumble', '64738', 'beide'], ['TeamSpeak', '9987/udp, 30033/tcp', 'udp'], ['Factorio', '34197', 'udp'],
    ['ARK', '7777-7778/udp, 27015/udp', 'udp'], ['Project Zomboid', '16261-16262', 'udp'],
];
/** immer geschützt (zusätzlich zur Liste vom Server; SSH kommt vom Server, ohne Liste Port 22) – das Root-Script prüft ohnehin selbst */
const FW_CARD_PROTECTED = [['80', 'HTTP'], ['443', 'HTTPS'], ['25', 'Mail'], ['3478', 'TURN'], ['5349', 'TURN-TLS'],
    ['49160-49400', 'TURN-Relais'], ['21', 'FTPS'], ['40000-40050', 'FTPS passiv']];
const FW_CARD_COMMENT_RX = '/^[A-Za-z0-9 äöüÄÖÜß._:()\-]{0,60}$/u';

/** „25565“ oder „2456-2458“ → [von, bis] oder null (1–65535, von < bis, höchstens 1000 Ports) */
function sv_fw_port(string $p): ?array {
    if (!preg_match('/^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/', $p, $m)) return null;
    $a = (int)$m[1]; $b = isset($m[2]) ? (int)$m[2] : $a;
    if ($a > 65535 || $b > 65535) return null;
    if (isset($m[2]) && ($a >= $b || $b - $a + 1 > 1000)) return null;
    return [$a, $b];
}
/** Quelle: „-“ (alle) oder IPv4/IPv6-Adresse bzw. Netz (Präfix 1–32 / 1–128) */
function sv_fw_src_ok(string $s): bool {
    if ($s === '-') return true;
    if (!preg_match('#^([0-9A-Fa-f.:]{2,39})(?:/([0-9]{1,3}))?$#', $s, $m)) return false;
    $v6 = strpos($m[1], ':') !== false;
    if (!filter_var($m[1], FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)) return false;
    return !isset($m[2]) || ((int)$m[2] >= 1 && (int)$m[2] <= ($v6 ? 128 : 32));
}
function sv_fw_spec_ok(string $spec): bool {
    return (bool)preg_match('#^([0-9-]{1,11})/(tcp|udp|beide)$#', $spec, $m) && sv_fw_port($m[1]) !== null;
}
/** Argument eines Firewall-Auftrags gültig? (gleiche Form wie im Agent) */
function sv_fw_arg_ok(string $action, string $arg): bool {
    if ($action === 'fw_pelican') return in_array($arg, ['an', 'aus'], true);
    $p = explode(' ', $arg, 3);
    if ($action === 'fw_close') return count($p) === 2 && sv_fw_spec_ok($p[0]) && sv_fw_src_ok($p[1]);
    if ($action !== 'fw_open' || count($p) < 2) return false;
    $specs = explode(',', $p[0]);
    if (count($specs) > 6 || in_array(false, array_map('sv_fw_spec_ok', $specs), true) || !sv_fw_src_ok($p[1])) return false;
    $c = $p[2] ?? null;
    return $c === null || ($c !== '' && strlen($c) <= 60 && trim($c) === $c && strpos($c, '  ') === false && preg_match(FW_CARD_COMMENT_RX, $c));
}
/** überschneidet sich [von, bis] mit einem geschützten Port? → Beschreibung oder '' */
function sv_fw_protected_hit(array $r, array $protected): string {
    foreach ($protected as $p) {
        $pp = sv_fw_port((string)($p['port'] ?? $p[0] ?? ''));
        if ($pp && $r[0] <= $pp[1] && $pp[0] <= $r[1]) return (string)($p['port'] ?? $p[0]) . ' (' . (string)($p['label'] ?? $p[1] ?? '') . ')';
    }
    return '';
}
/**
 * Formular „Port freigeben“ → Argument für fw_open („SPEC[,SPEC…] QUELLE [KOMMENTAR]“). Wirft InvalidArgumentException mit Grund.
 * $ports: „25565“, „2456-2458“ oder Liste „7777/udp, 15000/udp“ (Einträge ohne /proto bekommen $proto)
 */
function sv_fw_open_arg(string $ports, string $proto, string $src, string $comment, array $protected = []): string {
    $proto = in_array($proto, ['tcp', 'udp', 'beide'], true) ? $proto : '';
    $parts = preg_split('/[\s,;]+/', trim($ports), -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) throw new InvalidArgumentException('Bitte einen Port oder Bereich angeben (z. B. 25565 oder 2456-2458).');
    if (count($parts) > 6) throw new InvalidArgumentException('Höchstens 6 Ports oder Bereiche auf einmal.');
    $protected = array_merge($protected ?: [['22', 'SSH']], FW_CARD_PROTECTED);
    $specs = [];
    foreach ($parts as $x) {
        $pp = strtolower($x); $pr = $proto;
        if (strpos($pp, '/') !== false) [$pp, $pr] = explode('/', $pp, 2);
        $r = sv_fw_port($pp);
        if (!$r) throw new InvalidArgumentException('Ungültiger Port oder Bereich: „' . mb_substr($x, 0, 20) . '“ (1–65535; Bereich VON-BIS mit höchstens 1000 Ports).');
        if (!in_array($pr, ['tcp', 'udp', 'beide'], true)) throw new InvalidArgumentException('Bitte TCP, UDP oder beide wählen.');
        if (($hit = sv_fw_protected_hit($r, $protected)) !== '') throw new InvalidArgumentException('Port ' . $pp . ' ist geschützt (' . $hit . ') und wird hier nie geöffnet oder geschlossen.');
        $specs[] = $pp . '/' . $pr;
    }
    $src = trim($src);
    if ($src === '' || in_array(strtolower($src), ['alle', 'any', '-'], true)) $src = '-';
    if (!sv_fw_src_ok($src)) throw new InvalidArgumentException('Ungültige Quelle – leer lassen (alle) oder eine IP-Adresse bzw. ein Netz wie 203.0.113.0/24 angeben.');
    $comment = trim((string)preg_replace('/\s+/u', ' ', $comment));
    if (strlen($comment) > 60 || !preg_match(FW_CARD_COMMENT_RX, $comment)) throw new InvalidArgumentException('Kommentar: höchstens 60 Zeichen, nur Buchstaben, Ziffern, Leerzeichen und . _ : ( ) -');
    return implode(',', array_unique($specs)) . ' ' . $src . ($comment !== '' ? ' ' . $comment : '');
}

function sv_fw_card(?array $fw, ?callable $btn = null, bool $su = false, bool $needCode = false): string {
    $h = '<div class="panel sv-fw sz-xl" id="sv-fw"><div class="panel-title"><span>// ' . gn_img('baukasten', 22) . ' Firewall</span>';
    if (!$fw) return $h . '</div><p class="muted">Noch keine Angaben – nach dem nächsten <code>ghostnode update</code> verfügbar (dann auch im Terminal: <code>ghostnode firewall status</code>).</p></div>';
    $ufw = !empty($fw['ufw_active']);
    $h .= '<span class="' . ($ufw ? 'sv-ok' : 'sv-warn') . '">' . ($ufw ? '● ufw aktiv' : '● ufw aus') . '</span></div>';
    $h .= '<div class="sv-fw-state small">'
        . '<span>Docker-Kette (Spielserver): <b class="' . (!empty($fw['docker']) ? (!empty($fw['jump']) ? 'sv-ok' : 'sv-warn') : '') . '">'
        . (!empty($fw['docker']) ? (!empty($fw['jump']) ? 'aktiv' : 'Sprung fehlt (ghostnode update --only=fw)') : 'kein Docker') . '</b></span>'
        . '<span>Letzter Abgleich: <b>' . (!empty($fw['last_sync']) ? e(date('d.m. H:i', (int)$fw['last_sync'])) : '–') . '</b>'
        . (isset($fw['ok']) && !$fw['ok'] ? ' <b class="sv-bad">mit Fehlern</b>' : '') . '</span></div>';
    foreach ((array)($fw['notes'] ?? []) as $n) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' ' . e((string)$n) . '</p>';
    // Tabelle: geschützte Ports (System) + eigene Regeln
    $h .= '<div class="sv-fw-scroll"><table class="sv-t sv-fw-t"><thead><tr><th scope="col">Port</th><th scope="col">Protokoll</th><th scope="col">Quelle</th><th scope="col">Kommentar</th><th scope="col">Herkunft</th><th scope="col">Aktion</th></tr></thead><tbody>';
    $protoName = ['tcp' => 'TCP', 'udp' => 'UDP', 'both' => 'TCP + UDP'];
    foreach ((array)($fw['protected'] ?? []) as $p) {
        $h .= '<tr class="sv-fw-sys"><td><code>' . e((string)($p['port'] ?? '')) . '</code></td><td>alle</td><td>alle</td><td>' . e((string)($p['label'] ?? '')) . '</td>'
            . '<td><span class="sv-fw-badge sys">System</span></td><td class="muted small">geschützt</td></tr>';
    }
    $rules = (array)($fw['rules'] ?? []);
    foreach ($rules as $r) {
        $origin = (string)($r['origin'] ?? ''); $pel = strpos($origin, 'pelican:') === 0;
        $proto = (string)($r['proto'] ?? ''); $src = (string)($r['src'] ?? 'any'); $port = (string)($r['port'] ?? '');
        $action = '<span class="muted small">wird automatisch verwaltet</span>';
        if (!$pel) {
            $arg = $port . '/' . ($proto === 'both' ? 'beide' : $proto) . ' ' . ($src === 'any' ? '-' : $src);
            $action = $btn && sv_fw_arg_ok('fw_close', $arg) ? $btn('fw_close', '✕ schließen', 'Port ' . $port . ' (' . ($protoName[$proto] ?? $proto) . ') schließen?', $arg) : '';
        }
        $h .= '<tr><td><code>' . e($port) . '</code></td><td>' . e($protoName[$proto] ?? $proto) . '</td><td>' . ($src === 'any' ? 'alle' : '<code>' . e($src) . '</code>') . '</td>'
            . '<td>' . e((string)($r['comment'] ?? '')) . '</td><td><span class="sv-fw-badge ' . ($pel ? 'pel">Pelican' : 'man">Manuell') . '</span></td><td style="text-align:right">' . $action . '</td></tr>';
    }
    if (!$rules) $h .= '<tr><td colspan="6" class="muted">Noch keine eigenen Freigaben.</td></tr>';
    $h .= '</tbody></table></div>';
    // Pelican-Automatik
    if (!empty($fw['pelican'])) {
        $on = !empty($fw['pelican_auto']);
        $h .= '<div class="sv-fw-row"><span>Pelican-Ports automatisch freigeben: <b class="' . ($on ? 'sv-ok' : 'sv-warn') . '">' . ($on ? 'an' : 'aus') . '</b></span>'
            . ($btn ? $btn('fw_pelican', $on ? 'Automatik ausschalten' : 'Automatik einschalten', $on ? 'Pelican-Ports nicht mehr automatisch freigeben? Die automatisch geöffneten Ports werden geschlossen.' : 'Ports aller Pelican-Server automatisch freigeben (TCP + UDP)?', $on ? 'aus' : 'an') : '')
            . '</div><p class="muted small">Ist die Automatik an, öffnet der Server jede Minute die Ports, die im Panel einem Server zugewiesen sind, und schließt sie wieder, wenn der Server oder die Zuweisung entfernt wird.</p>';
    }
    // Formular „Port freigeben“
    $dis = $su ? '' : ' disabled title="Nur RootAdmins"';
    $h .= '<form method="POST" class="sv-fw-form" id="svFwForm">' . zs_tab_fields() . '<input type="hidden" name="action" value="sv_fw_open">'
        . '<div class="sv-fw-presets" role="group" aria-label="Vorlagen"><span class="muted small">Vorlagen:</span>';
    foreach (FW_CARD_PRESETS as [$name, $ports, $proto])
        $h .= ' <button type="button" class="btn btn-sm" data-fw-ports="' . e($ports) . '" data-fw-proto="' . e($proto) . '" data-fw-comment="' . e($name) . '"' . $dis . '>' . e($name) . '</button>';
    $h .= '</div><div class="sv-fw-fields">'
        . '<label class="field">Port oder Bereich<input name="ports" id="svFwPorts" required maxlength="80" autocomplete="off" placeholder="z. B. 25565 oder 2456-2458" pattern="[0-9a-z/ ,\-]{1,80}"' . $dis . '></label>'
        . '<fieldset class="sv-fw-proto"><legend>Protokoll</legend>';
    foreach (['tcp' => 'TCP', 'udp' => 'UDP', 'beide' => 'beide'] as $v => $l)
        $h .= '<label><input type="radio" name="proto" value="' . $v . '"' . ($v === 'tcp' ? ' checked' : '') . $dis . '> ' . $l . '</label>';
    $h .= '</fieldset>'
        . '<label class="field">Quelle (optional)<input name="src" maxlength="43" autocomplete="off" placeholder="alle – oder z. B. 203.0.113.0/24"' . $dis . '></label>'
        . '<label class="field">Kommentar<input name="comment" maxlength="60" autocomplete="off" placeholder="z. B. Minecraft Java"' . $dis . '></label>'
        . ($su && $needCode ? '<label class="field">Server-Code<input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required placeholder="6 Ziffern"></label>' : '')
        . '</div><p class="sv-fw-row"><button class="btn btn-gold"' . $dis . '>Port freigeben</button>'
        . '<span class="muted small">Mehrere Ports: mit Komma trennen, Protokoll je Port mit „/udp“ oder „/tcp“ (z. B. 7777/udp, 15000/udp). Gilt für ufw und für Spielserver in Docker.</span></p></form>';
    return $h . '</div>';
}
