<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🔗 GhostChat-Brücken“ (unter der GhostChat-Karte) – Discord/Telegram über mautrix (Root-Script-Block „gn-matrixbruecke“,
 * server/module/72-matrixbruecke.sh). Anzeige für system.manage; steuern (Brücke an/aus, Raum verbinden/trennen) NUR RootAdmins und die Besitzerin,
 * nie in „Ansicht als Rolle“, nie aus der Admin-App, immer mit frischem Passwort + 2FA (sv_stepup, 5 Minuten) – wie „🧩 Dienste“. Weg: Formular
 * (CSRF, Recht system.manage) → admin_mxb_post → sv_request('matrix_bruecke', …) (RootAdmin-Liste, Geräte-Freigabe, Audit) → Root-Agent prüft
 * dieselbe Form (Block „gn-matrixbruecke-agent“: mxb_parse, nur Superuser) → „ghostnode matrix bruecke …“ prüft ein drittes Mal (🔞-Liste, Zustand
 * dev.ghostnode-labs.adult, Verschlüsselung, Webseite). Bot-Tokens gibt es hier nie – nur auf dem Server (`ghostnode matrix bruecke … zugang`, verdeckt).
 * Verbinden: vorher hier mx_bridge_allowed (🔞-Räume nie, Fehler → nein); bei Not-Aus weder Verbinden noch Einschalten.
 */

const SV_MXB_ACTIONS = ['matrix_bruecke'];
const MXB_ADMIN_ACTIONS = ['sv_mxb' => 'system.manage'];
const MXB_CARD_NAMES = ['discord' => ['Discord', 'Kanal-ID (15–21 Ziffern)', 'Discord ist ein US-Anbieter (CLOUD Act)'],
    'telegram' => ['Telegram', 'Chat-ID (-100… oder channel:N)', 'Telegram ist ein externer Anbieter (Sitz Dubai)']];
const MXB_ROOM_RE = '/^!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+\/-]{1,200}:[a-z0-9.-]{1,200}(?::[0-9]{1,5})?)$/D';
const MXB_REMOTE_RE = ['discord' => '/^[0-9]{15,21}$/D', 'telegram' => '/^(?:-?[0-9]{1,20}|(?:channel|chat):[0-9]{1,15})$/D'];

/** „BRÜCKE an|aus“ | „BRÜCKE verbinden !RAUM FERN“ | „BRÜCKE trennen !RAUM“ → Teile oder null (gleiche Form: mxb_parse im Agent) */
function mxb_parse(string $arg): ?array {
    if ($arg === '' || strlen($arg) > 320 || $arg !== trim($arg) || str_contains($arg, '  ')) return null;
    $p = explode(' ', $arg);
    if (count($p) < 2 || !isset(MXB_CARD_NAMES[$p[0]])) return null;
    if (in_array($p[1], ['an', 'aus'], true) && count($p) === 2) return $p;
    if ($p[1] === 'trennen' && count($p) === 3 && preg_match(MXB_ROOM_RE, $p[2])) return $p;
    if ($p[1] === 'verbinden' && count($p) === 4 && preg_match(MXB_ROOM_RE, $p[2]) && preg_match(MXB_REMOTE_RE[$p[0]], $p[3])) return $p;
    return null;
}
function mxb_arg_ok(string $arg): bool { return mxb_parse($arg) !== null; }

/** darf $me die Brücken steuern? Nur RootAdmins und die Besitzerin (nie Vorschau) */
function mxb_allowed(?array $me): bool {
    if (!$me || !empty($me['preview'])) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/server_tab.php';
    return sv_is_superuser($me) || roles_is_owner($me);
}

/** Zusatzregeln in sv_request: nur RootAdmins/Besitzerin, nie Admin-App, Step-up, kein Not-Aus beim Einschalten/Verbinden, 🔞-Prüfung der Webseite */
function mxb_request_check(string $arg, ?array $as = null, ?array $me = null): void {
    $me = $me ?? $as ?? current_user();
    if ($as !== null) throw new InvalidArgumentException('GhostChat-Brücken gehen nur in der Zentrale (mit Passwort + 2FA), nie aus der Admin-App.');
    if (!mxb_allowed($me)) throw new InvalidArgumentException('GhostChat-Brücken steuern nur RootAdmins und die Besitzerin.');
    if (!sv_is_superuser($me)) throw new InvalidArgumentException('👑 Der Server kennt dich noch nicht als Besitzerin – einmal als root: ghostnode superuser besitzerin ' . (string)($me['username'] ?? 'NAME'));
    if (!sv_stepup_ok($me)) throw new InvalidArgumentException('Bitte zuerst mit Passwort und 2FA bestätigen (gilt 5 Minuten).');
    $p = mxb_parse($arg);
    if (!$p) throw new InvalidArgumentException('Ungültige Angabe.');
    if (in_array($p[1], ['an', 'verbinden'], true)) {
        require_once __DIR__ . '/../modules/nexusacct.php';
        if (nx_panic_on()) throw new InvalidArgumentException('Not-Aus ist an – Brücken bleiben angehalten.');
    }
    if ($p[1] === 'verbinden') {
        require_once __DIR__ . '/../modules/matrix.php';
        if (!mx_bridge_allowed($p[2])) throw new InvalidArgumentException('🔞-Räume (und alles, was nicht sicher geprüft werden kann) werden nie mit einer Brücke verbunden.');
    }
}

/** POST „sv_mxb“ der Karte → Meldung; Fehler: InvalidArgumentException (protokolliert) */
function admin_mxb_post(?array $me, array $in): string {
    $op = (string)($in['op'] ?? ''); $br = (string)($in['bruecke'] ?? '');
    if (!mxb_allowed($me)) {
        audit('🔗 GhostChat-Brücken: abgelehnt', (!$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'kein RootAdmin')) . ' → ' . mb_substr($op, 0, 12), 'security', $me);
        throw new InvalidArgumentException('GhostChat-Brücken steuern nur RootAdmins und die Besitzerin.');
    }
    if (!isset(MXB_CARD_NAMES[$br]) || !in_array($op, ['an', 'aus', 'verbinden', 'trennen'], true)) throw new InvalidArgumentException('Unbekannte Aktion.');
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    if (!sv_stepup_ok($me)) {
        if (trim((string)($in['password'] ?? '')) === '') throw new InvalidArgumentException('Bitte mit Passwort und 2FA bestätigen.');
        sv_stepup($me, (string)$in['password'], (string)($in['code'] ?? ''), !empty($in['wa_ok']));
    }
    $room = trim((string)($in['raum'] ?? '')); $remote = trim((string)($in['fern'] ?? ''));
    $arg = $br . ' ' . $op . ($op === 'verbinden' ? ' ' . $room . ' ' . $remote : ($op === 'trennen' ? ' ' . $room : ''));
    if (!mxb_arg_ok($arg)) throw new InvalidArgumentException($op === 'verbinden' ? 'Raum-ID (!…) oder ' . MXB_CARD_NAMES[$br][1] . ' ungültig.' : 'Ungültige Angabe.');
    return sv_request('matrix_bruecke', $arg);
}

/** Karte (HTML) oder '' – $d = Stand vom Agent (status.json → „matrix_bruecken“), nur wenn GhostChat eingerichtet ist */
function sv_matrix_bruecken_card(?array $d, ?array $u, bool $installed): string {
    if (!$installed || !$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) return '';
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    $d = is_array($d) ? $d : [];
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $ver = fn($v) => is_string($v) && preg_match('/^v[0-9]{1,2}\.[0-9]{1,5}\.[0-9]{1,3}$/', $v) ? $v : '';
    $can = mxb_allowed($u);
    $form = fn(string $br, string $op, string $inner, string $btn, string $cls = 'btn-gold') => '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px">' . csrf_field()
        . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_mxb"><input type="hidden" name="bruecke" value="' . e($br) . '">'
        . '<input type="hidden" name="op" value="' . e($op) . '">' . $inner . (sv_stepup_ok($u) ? '' : sv_stepup_fields($u) . ' ') . '<button class="btn btn-sm ' . $cls . '">' . e($btn) . '</button></form>';
    $h = '<div class="panel sv-matrix-bruecken sz-m"><div class="panel-title"><span>// 🔗 GhostChat-Brücken (Discord · Telegram)</span></div>';
    if (!empty($d['panik'])) $h .= $row('Zustand', 'Not-Aus – Brücken angehalten', 'sv-bad');
    elseif (!empty($d['halt'])) $h .= $row('Zustand', 'angehalten – 🔞-Ausschluss-Liste nicht lesbar (fail closed)', 'sv-bad');
    $svc = is_array($d['services'] ?? null) ? $d['services'] : [];
    foreach (MXB_CARD_NAMES as $k => [$label, , $note]) {
        $b = is_array($d['bridges'][$k] ?? null) ? $d['bridges'][$k] : [];
        $on = !empty($b['on']);
        $txt = $on ? '● an' . (($v = $ver($b['version'] ?? null)) !== '' ? ' · mautrix-' . $k . ' ' . e($v) : '')
            . (array_key_exists($k, $svc) && $svc[$k] === false ? ' <span class="sv-warn small">(Container läuft nicht)</span>' : '')
            . (empty($b['login']) ? ' <span class="sv-warn small">· Bot nicht angemeldet (Server: <code>ghostnode matrix bruecke ' . e($k) . ' zugang</code>)</span>' : ' · Bot ' . e((string)($b['bot'] ?? '')))
            : '○ aus';
        $h .= $row($label, $txt, $on ? 'sv-ok' : '');
    }
    $links = is_array($d['links'] ?? null) ? $d['links'] : [];
    $h .= '<p class="muted small" style="margin:10px 0 4px">Verbundene Räume (nur ausdrücklich verbundene, unverschlüsselte Räume dieses Servers – nie 🔞; geprüft jede Minute, Verstoß → sofort getrennt):</p>';
    if (!$links) $h .= '<p class="muted small">noch keiner.</p>';
    else {
        $h .= '<ul class="small" style="margin:0 0 8px;padding-left:18px;overflow-wrap:anywhere">';
        foreach ($links as $l) {
            if (!is_array($l) || !isset(MXB_CARD_NAMES[$l['bridge'] ?? '']) || !is_string($l['room'] ?? null) || !preg_match(MXB_ROOM_RE, $l['room'])) continue;
            $h .= '<li>' . e(MXB_CARD_NAMES[$l['bridge']][0]) . ' ' . e((string)($l['remote'] ?? '')) . ' ↔ ' . (($l['name'] ?? '') !== '' ? '„' . e((string)$l['name']) . '“ ' : '')
                . '<code>' . e($l['room']) . '</code>' . ($can ? $form($l['bridge'], 'trennen', '<input type="hidden" name="raum" value="' . e($l['room']) . '">', 'trennen', 'btn-danger') : '') . '</li>';
        }
        $h .= '</ul>';
    }
    foreach ((array)($d['entfernt'] ?? []) as $x) if (is_array($x) && is_string($x['room'] ?? null))
        $h .= '<p class="sv-warn small" style="margin:2px 0">⚠ Wache trennte ' . e((string)($x['bridge'] ?? '')) . ' von <code>' . e($x['room']) . '</code> (' . e((string)($x['grund'] ?? '')) . ')</p>';
    $h .= '<p class="muted small">Nur Relay: ein Bot je Dienst leitet weiter (Name vorn) – niemand meldet sich mit eigenem Discord-/Telegram-Konto an. '
        . 'Im Raum erscheint ein Hinweis: keine Ende-zu-Ende-Verschlüsselung, externe Anbieter – ' . e(MXB_CARD_NAMES['discord'][2]) . '; ' . e(MXB_CARD_NAMES['telegram'][2]) . '. '
        . 'Verschlüsselte Räume lassen sich nicht verbinden (die Brücke müsste mitlesen) – dafür einen Raum ohne Verschlüsselung anlegen. Bot-Tokens nur auf dem Server (verdeckt).</p>';
    if ($can) {
        foreach (MXB_CARD_NAMES as $k => [$label, $ph]) {
            $on = !empty($d['bridges'][$k]['on']);
            if ($on) $h .= $form($k, 'verbinden', '<input type="text" name="raum" required maxlength="255" placeholder="!Raum-ID" aria-label="' . e('Raum-ID für ' . $label) . '" style="min-height:32px">'
                . '<input type="text" name="fern" required maxlength="40" placeholder="' . e($ph) . '" aria-label="' . e($label . ' ' . $ph) . '" style="min-height:32px">', 'Raum mit ' . $label . ' verbinden');
            $h .= $form($k, $on ? 'aus' : 'an', '', $label . '-Brücke ' . ($on ? 'ausschalten (trennt alle Räume)' : 'einschalten'), $on ? 'btn-danger' : 'btn-gold');
        }
        $h .= '<span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span>';
    } else $h .= '<p class="muted small">Steuern dürfen nur RootAdmins und die Besitzerin (auf dem Server: <code>ghostnode matrix bruecke status</code>).</p>';
    return $h . '</div>';
}
