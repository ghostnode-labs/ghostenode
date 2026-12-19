<?php
// SPDX-License-Identifier: AGPL-3.0-only
// 💬 Reiter „GhostChat“ der Zentrale (nur RootAdmins/Besitzerin nach Regel „A“, inc/modules/ghostchat.php). Ändern nur mit CSRF,
// Bestätigungsdialog, frischer Bestätigung (sv_stepup) und Audit; Fehler → nichts geändert. 🔞 GhostStrip Chat: nur Platzhalter.
require_once __DIR__ . '/../modules/ghostchat.php';
require_once __DIR__ . '/../modules/chatann.php';

const GC_AREAS = ['home'=>'Übersicht', 'users'=>'Konten', 'rooms'=>'Räume', 'tree'=>'Space-Baum',
    'reports'=>'Meldungen', 'media'=>'Medien', 'servers'=>'Föderation', 'notice'=>'Server-Mitteilung',
    'new'=>'Raum anlegen', 'ann'=>'📣 Ankündigungen', 'strip'=>'🔞 GhostStrip Chat'];
const GC_OPS = ['lock'=>'Konto sperren', 'unlock'=>'Konto entsperren', 'disable'=>'Konto dauerhaft deaktivieren',
    'device'=>'Gerät abmelden', 'notice'=>'Mitteilung senden', 'create'=>'Privaten Raum anlegen',
    'space'=>'Private Kategorie anlegen', 'promote'=>'Mich zum Raum-Admin machen', 'block'=>'Raum blockieren',
    'delete'=>'Raum blockieren und endgültig löschen', 'publish'=>'Im öffentlichen Raumverzeichnis anzeigen',
    'resolve'=>'Als erledigt markieren und Meldung löschen', 'quarantine'=>'In Quarantäne verschieben',
    'remove'=>'Medium endgültig löschen', 'reset'=>'Verbindung zurücksetzen'];

function gc_input(array $data, string $key): string {
    return is_string($data[$key] ?? null) ? $data[$key] : '';
}

/** Bereiche, die über ?gc= erreichbar sind (Detailseiten ohne eigenen Menüpunkt) */
const GC_DETAIL = ['profile', 'room', 'report', 'uploads'];

// admin.php führt vor dem Dispatch guard_post() aus (Herkunft + Formular-Schutz); hier zusätzlich: Aktion bekannt, Dialog bestätigt,
// Formular-Schutz, Zugang + frische Bestätigung (mxa_issue_reason, auch in GhostChatAdmin::change) – sonst nichts geändert.
function gc_post(array $me, array $data): string {
    $op = gc_input($data, 'gc_op');
    $label = GC_OPS[$op] ?? 'GhostChat';
    $target = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', gc_input($data, 'gc_id')) ?? '', 0, 120);
    $why = '';
    try {
        if (!isset(GC_OPS[$op]) || gc_input($data, 'gc_confirm') !== 'yes' ||
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_valid()) throw new RuntimeException();
        if (($why = mxa_issue_reason($me)) !== '') throw new RuntimeException();
        $client = new GhostChatAdmin($me);
        $client->change($op, gc_input($data, 'gc_id'), gc_input($data, 'gc_value'));
    } catch (Throwable) {
        audit('GhostChat-Admin: ' . $label . ' abgelehnt', $target . ($why !== '' ? ' · ' . $why : ''), 'security', $me);
        throw new InvalidArgumentException($why !== '' ? mxa_reason_text($why) : 'Aktion fehlgeschlagen. Bitte Zugang und Ziel prüfen.');
    }
    audit('GhostChat-Admin: ' . $label, $target, 'security', $me);
    return 'GhostChat hat die Anfrage angenommen.';
}

/**
 * 📣 Ankündigungs-Bot: Einstellung speichern / Testmitteilung. Gleiche Regeln wie gc_post: POST + CSRF + Bestätigung + Zugang mit frischer
 * Bestätigung (mxa_issue_reason, nur RootAdmins/Besitzerin) – sonst nichts geändert, Ablehnung im Audit.
 */
function gc_ann_post(array $me, array $data): string {
    $op = gc_input($data, 'gc_op'); $why = '';
    try {
        if (!in_array($op, ['ann_save', 'ann_test'], true) || gc_input($data, 'gc_confirm') !== 'yes' ||
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_valid()) throw new RuntimeException();
        if (($why = mxa_issue_reason($me)) !== '') throw new RuntimeException();
    } catch (Throwable) {
        audit('GhostChat-Ankündigungen abgelehnt', $op . ($why !== '' ? ' · ' . $why : ''), 'security', $me);
        throw new InvalidArgumentException($why !== '' ? mxa_reason_text($why) : 'Aktion fehlgeschlagen.');
    }
    return $op === 'ann_test' ? ca_test($me) : ca_save($data, $me);
}

/** Karte „📣 Ankündigungen“ (Raum, Arten, Testmitteilung) */
function gc_ann_card(): string {
    $cfg = ca_cfg(); $info = ca_rooms_info(); $pause = ca_paused_reason();
    $out = '';
    $state = $pause !== '' ? '🔴 pausiert – ' . $pause : ($cfg['room'] !== '' ? '🟢 aktiv' : '⚪ aus');
    $out .= gc_card('Stand', '<p>' . e($state) . '</p><p>Letzter Lauf: ' . e(setting('chatann_last', '–') ?: '–') . '</p><p>Offene Aufträge am Server: ' . (int)ca_spool_pending() . '</p>'
        . '<p>Gesendet wird als Systemkonto, nur kurze Hinweise mit Link. Nie 🔞, nie bei Not-Aus oder Wartung.</p>');
    if (!gc_writable()) return $out . gc_card('Einstellung', '<p>Zum Ändern zuerst bestätigen (siehe oben).</p>', 'xl');
    $opts = '<option value="">– aus –</option>';
    foreach ($info['rooms'] as $id => $name) $opts .= '<option value="' . e($id) . '"' . ($id === $cfg['room'] ? ' selected' : '') . '>' . e($name) . '</option>';
    $kinds = '';
    foreach (CA_KINDS as $k => [$ic, $label]) $kinds .= '<label class="gc-row"><input type="checkbox" name="kind[' . e($k) . ']" value="1"' . ($cfg['on'][$k] ? ' checked' : '') . '> ' . e($ic . ' ' . $label) . '</label>';
    $max = '<select name="max" aria-label="Höchstens je Art und Lauf">';
    for ($i = 1; $i <= CA_MAX_PER_RUN; $i++) $max .= '<option value="' . $i . '"' . ($i === $cfg['max'] ? ' selected' : '') . '>' . $i . '</option>';
    $max .= '</select>';
    $hidden = fn(string $op) => '<input type="hidden" name="action" value="ghostchat_ann"><input type="hidden" name="tab" value="ghostchat"><input type="hidden" name="gc_op" value="' . $op
        . '"><input type="hidden" name="gc_id" value="Ankündigungen"><input type="hidden" name="gc_value" value=""><input type="hidden" name="gc_confirm" value="">';
    $form = '<form class="gc-change gc-row" method="post" action="admin.php?tab=ghostchat&amp;gc=ann">' . csrf_field() . $hidden('ann_save')
        . '<label>Zielraum (nur normale Räume)<br>' . '<select name="room">' . $opts . '</select></label>' . $kinds
        . '<label>Höchstens je Art und Lauf ' . $max . '</label><button type="submit" class="btn btn-sm">Ankündigungen speichern</button></form>';
    if ($info['why'] !== '') $form = '<p>' . e($info['why']) . '</p>' . $form;
    $test = '<form class="gc-change gc-row" method="post" action="admin.php?tab=ghostchat&amp;gc=ann">' . csrf_field() . $hidden('ann_test') . '<button type="submit" class="btn btn-sm">Testmitteilung senden</button></form>';
    return $out . gc_card('Einstellung', $form, 'l') . gc_card('Test', $test, 's');
}

/** Ändern erlaubt? (frische Bestätigung) – gc_form zeigt sonst keine Knöpfe */
function gc_writable(?bool $set = null): bool {
    static $w = false;
    if ($set !== null) $w = $set;
    return $w;
}

function gc_link(string $area, string $label, string $id = '', array $more = [], bool $current = false): string {
    $args = ['tab'=>'ghostchat', 'gc'=>$area] + ($id !== '' ? ['target'=>$id] : []) + $more;
    return '<a class="btn btn-sm" ' . ($current ? 'aria-current="page" ' : '') . 'href="admin.php?' . e(http_build_query($args)) . '">' . e($label) . '</a>';
}

function gc_form(string $op, string $id = '', string $value = ''): string {
    if (!gc_writable()) return '';
    $fields = ['action'=>'ghostchat_change','tab'=>'ghostchat','gc_op'=>$op,'gc_id'=>$id,'gc_confirm'=>''];
    $html = '<form class="gc-change gc-row" method="post" action="admin.php?tab=ghostchat">' . csrf_field();
    if ($op === 'notice') {
        unset($fields['gc_id']);
        $html .= '<label>Matrix-ID<input required name="gc_id" maxlength="255" value="' . e($id) . '"></label>'
            . '<label>Nachricht<textarea required name="gc_value" maxlength="2000"></textarea></label>';
    } elseif ($op === 'create' || $op === 'space') {
        $html .= '<label>Name<input name="gc_value" required maxlength="100"></label>';
    } else $fields['gc_value'] = $value;
    foreach ($fields as $key=>$v) $html .= '<input type="hidden" name="' . $key . '" value="' . e($v) . '">';
    $danger = in_array($op, ['delete','remove','disable','resolve','block','lock'], true);
    return $html . '<button type="submit" class="btn ' . ($danger ? 'btn-danger' : 'btn-sm') . '">' . e(GC_OPS[$op]) . '</button></form>';
}

function gc_card(string $title, string $content, string $size = 'm'): string {
    return '<section class="panel sz-' . $size . '"><div class="panel-title"><span>' . e($title) . '</span></div>' . $content . '</section>';
}

function gc_items(array $items): string {
    return $items ? '<div class="gc-item">' . implode('</div><div class="gc-item">', $items) . '</div>' : '<p>Keine Einträge auf dieser Seite.</p>';
}

function gc_content(GhostChatAdmin $api, string $area, array $get): string {
    $id = gc_input($get, 'target');
    $from = gc_input($get, 'from');
    $q = mb_substr(gc_input($get, 'q'), 0, 100);
    if ($area === 'home') {
        $h = $api->health();
        $out = gc_card('Gesundheit und Statistik', $h['filter'] ? '🟢 Bereit' : '🟡 Raumfunktionen gesperrt', 'xl');
        foreach (['Synapse'=>'🟢 ' . $h['version'], 'Raumfilter'=>$h['filter'] ? '🟢 Aktiv' : '🔴 Gesperrt',
            'Konten'=>$h['users'], 'Konten mit Medien'=>$h['uploaders']] as $label=>$value) {
            $out .= gc_card($label, '<div class="gc-value">' . e($value) . '</div>', 's');
        }
        return $out . gc_card('Angemeldet als', e($h['actor']), 'xl');
    }
    if ($area === 'new') return gc_card('Raum', gc_form('create')) . gc_card('Kategorie', gc_form('space'));
    if ($area === 'notice') return gc_card('Server-Mitteilung', gc_form('notice', $id), 'xl');
    if ($area === 'profile') {
        $page = max(0, (int)$from);
        $p = $api->profile($id, $page);
        $info = '<p>GhostID · ' . ($p['uid'] ?: '–') . '</p><p>' . e(implode(' · ', $p['roles'])) . '</p>'
            . '<p>' . ($p['inactive'] ? 'Deaktiviert' : ($p['locked'] ? 'Gesperrt' : 'Aktiv')) . '</p>';
        $actions = gc_link('uploads', 'Medien', $id);
        if ($p['editable'] && !$p['inactive']) $actions .= gc_link('notice', 'Server-Mitteilung', $id)
            . gc_form($p['locked'] ? 'unlock' : 'lock', $id) . gc_form('disable', $id);
        $devices = [];
        foreach ($p['devices'] as $d) {
            $devices[] = e($d['display_name'] ?? '') . ' · ' . e($d['device_id']) . ' · '
                . (!empty($d['last_seen_ts']) ? date('d.m.Y H:i', (int)($d['last_seen_ts']/1000)) : '–')
                . ($p['editable'] ? gc_form('device', $id, $d['device_id']) : '');
        }
        $history = array_map(fn($ts)=>date('d.m.Y H:i', (int)($ts/1000)), $p['sessions']);
        $next = $p['more'] ? gc_link('profile','Weiter',$id,['from'=>$page + 20]) : '';
        return gc_card($id, $info . '<div class="gc-row">' . $actions . '</div>')
            . gc_card('Geräte', gc_items($devices))
            . gc_card('Sitzungen · zuletzt aktiv', gc_items($history))
            . gc_card('Räume', gc_items(array_map(fn($r)=>gc_link('room', $r, $r), $p['rooms'])) . $next);
    }
    if ($area === 'room') {
        [$r,$members] = $api->room($id);
        $actions = gc_link('tree', 'Space-Baum', $id);
        foreach (['promote','publish','block','delete'] as $op) $actions .= gc_form($op, $id);
        return gc_card($r['name'] ?? $id, '<p>' . e($id) . '</p><p>' . e($r['topic'] ?? '') . '</p><div class="gc-row">' . $actions . '</div>')
            . gc_card('Mitglieder', gc_items(array_map('e', $members)));
    }
    if ($area === 'report') {
        $r = $api->report($id);
        return gc_card('Meldung', gc_link('room', $r['room'], $r['room']) . '<p>' . e($r['by']) . '</p><p>'
            . e($r['reason']) . '</p><blockquote>' . e($r['body']) . '</blockquote>' . gc_form('resolve', $id), 'xl');
    }
    $search = '';
    $items = [];
    if ($area === 'tree' && $id !== '') {
        [$children,$next] = $api->children($id, $from);
        $search = gc_link('room', $id, $id);
        foreach ($children as $rid=>$name) $items[] = '<div class="gc-tree gc-row">' . gc_link('room', $name ?: $rid, $rid) . gc_link('tree','Unterräume', $rid) . '</div>';
    } else {
        $list = $area === 'tree' ? 'rooms' : $area;
        if (in_array($list, ['rooms','users'], true)) {
            $search = '<form method="get" class="gc-row"><input type="hidden" name="tab" value="ghostchat"><input type="hidden" name="gc" value="' . e($area)
                . '"><input type="search" aria-label="Suche" name="q" maxlength="100" value="' . e($q) . '"><button class="btn">Suchen</button></form>';
        }
        [$rows,$next] = $api->listing($list, $from, $q, $id);
        foreach ($rows as $r) {
            if ($area === 'tree' && ($r['room_type'] ?? '') !== 'm.space') continue;
            $items[] = match ($area) {
                'users'=>gc_link('profile', $r['name'], $r['name']) . ' ' . e($r['displayname'] ?? ''),
                'rooms','tree'=>gc_link($area === 'tree' ? 'tree' : 'room', ($r['name'] ?? '') ?: $r['room_id'], $r['room_id']) . ' · ' . e($r['room_id']),
                'reports'=>gc_link('report', '№ ' . $r['id'], (string)$r['id']) . ' ' . e($r['reason'] ?? ''),
                'media'=>gc_link('uploads', $r['user_id'], $r['user_id']) . ' · ' . (int)$r['media_count'] . ' 📎 · ' . (int)$r['media_length'] . ' B',
                'uploads'=>e($r['upload_name'] ?? $r['media_id']) . ' · ' . (int)$r['media_length'] . ' B<div class="gc-row">'
                    . gc_form('quarantine', $id, $r['media_id']) . gc_form('remove', $id, $r['media_id']) . '</div>',
                'servers'=>e($r['destination']) . ' · ' . (int)($r['retry_interval'] ?? 0) . ' ms' . gc_form('reset', $r['destination']),
            };
        }
    }
    $more = $next !== null ? gc_link($area, 'Weiter', $id, ['q'=>$q, 'from'=>$next]) : '';
    return gc_card($area === 'uploads' ? $id : GC_AREAS[$area], $search . gc_items($items) . $more, 'xl');
}

/** Bestätigungs-Formular (Passwort + 2FA bzw. Passkey, sv_stepup) direkt im Reiter – Rücksprung hierher */
function gc_stepup_form(array $me): string {
    $text = '<p>Ansehen geht sofort. Ändern erst nach frischer Bestätigung mit Passwort und 2FA (bzw. Passkey) – sie gilt 5 Minuten.</p>';
    if (!function_exists('sv_stepup_fields')) return $text;
    return $text . '<form method="post" class="gc-row" action="admin.php?tab=ghostchat">' . csrf_field()
        . '<input type="hidden" name="tab" value="ghostchat"><input type="hidden" name="action" value="sv_reauth">' . sv_stepup_fields($me)
        . '<button type="submit" class="btn btn-sm">Bestätigen</button></form>';
}

function gc_view(array $me, array $get): void {
    echo '<div class="gna-grid nx-masonry gc-admin">';
    $why = gc_read_reason($me);
    if ($why === '' && !mxa_conf()) $why = 'aus';
    if ($why !== '') {
        echo gc_card('GhostChat', '<p>' . e(mxa_reason_text($why)) . '</p>', 'xl') . '</div>';
        return;
    }
    gc_writable(mxa_issue_reason($me) === '');
    $area = gc_input($get, 'gc') ?: 'home';
    if (!isset(GC_AREAS[$area]) && !in_array($area, GC_DETAIL, true)) $area = 'home';
    $nav = '';
    foreach (GC_AREAS as $k=>$label) $nav .= gc_link($k, $label, '', [], $area === $k);
    echo gc_card('GhostChat', '<nav class="gc-row" aria-label="GhostChat">' . $nav . '</nav>', 'xl');
    if (!gc_writable()) echo gc_card('Ändern', gc_stepup_form($me), 'xl');
    try {
        echo $area === 'ann' ? gc_ann_card() : ($area === 'strip' ? gc_card('🔞 GhostStrip Chat', '<p>wird separat gebaut</p>')
            : gc_content(new GhostChatAdmin($me), $area, $get));
    } catch (Throwable) {
        echo gc_card('🔴 GhostChat', '<p>Ansicht nicht verfügbar. Bitte Zugang und Serverstatus prüfen.</p>', 'xl');
    }
    echo '</div>';
}
