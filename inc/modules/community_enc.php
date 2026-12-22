<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E6-1: 🔒-Kanäle im Browser – die enc_-Aktionen (gchooks.php) rufen dieselben Funktionen wie die App (rooms.php: rm_enc_*, rm_mod).
 * Keine eigenen Rechte, keine eigene Rechte-Logik. Verschlüsselt und entschlüsselt wird nur im Browser (assets/js/gc-roomcrypt.js): Die Webseite
 * sieht Klartext ausschließlich in einer Meldung. Nichts davon wird protokolliert.
 * $who kommt aus der Sitzung (gid_who); Kennungen gehen über gid_action (nx_out_public) nur öffentlich hinaus.
 */
require_once __DIR__ . '/community_rooms.php';

const GCE_ACTS = ['members', 'history', 'send', 'delete', 'report', 'pins', 'pin', 'unpin', 'queue', 'done', 'sanction'];
/** nur lesen; alles andere (auch die Warteschlange mit gemeldetem Klartext) nie in „Ansicht als Rolle“ */
const GCE_READ = ['members', 'history', 'pins'];
const GCE_SANCTIONS = ['timeout', 'ban', 'unban', 'kick'];

function gce_action(array $who, string $sub, array $in, array $user): array {
    if (!in_array($sub, GCE_ACTS, true)) throw new GidError('Unbekannte Aktion.');
    if (!in_array($sub, GCE_READ, true)) gch_need_real($user);
    $v = array_filter($in, 'is_scalar');   // Formularfelder; Listen nur bei env
    $room = (int)($v['room'] ?? 0);
    $flag = fn(string $k): bool => in_array((string)($v[$k] ?? ''), ['1', 'true'], true);
    $pick = fn(string ...$k): array => array_intersect_key($v, array_flip($k));
    $r = rm_enc_room($room);   // Text-Kanäle haben ihre room_-Aktionen
    switch ($sub) {
        case 'members':   // Mitglieder + Geräte + Epoche (wie die App), dazu Kanal-Kopf und eigene Rechte für die Anzeige
            return rm_enc_members($who, $room) + ['channel' => nw_room_head($r), 'access' => nw_room_access(rm_access($who, $r)), 'me' => (string)$who['vrc_id']];
        case 'history':
            return gce_history($who, $room, max(0, (int)($v['before'] ?? 0)), max(0, (int)($v['after'] ?? 0)), $flag('quiet') || !empty($user['preview']));
        case 'send':
            $env = is_array($in['env'] ?? null) ? $in['env'] : json_decode((string)($v['env'] ?? ''), true);
            if (!is_array($env) || array_filter($env, fn($x) => !is_scalar($x))) throw new GidError('Ungültige verschlüsselte Nachricht.');
            return rm_enc_post($who, $room, ['env' => $env] + $pick('mid', 'dev', 'epoch'));
        case 'delete':
            return rm_enc_delete($who, $room, (int)($v['id'] ?? 0));
        case 'report':
            return rm_enc_report($who, $room, ['unverified' => $flag('unverified')] + $pick('id', 'text', 'ts', 'rsig', 'ik_sig', 'reason', 'category'));
        case 'pins': {
            $o = rm_pins($who, $room);
            $o['items'] = gid_filter_posts($who, $o['items']);
            return $o;
        }
        case 'pin': case 'unpin':
            return rm_mod($who, $room, $sub, $pick('id'));
        case 'queue':   // diese Oberfläche kennzeichnet nicht bestätigte Meldungen
            return rm_mod($who, $room, 'queue', ['unverified' => 1]);
        case 'done':
            return rm_mod($who, $room, 'report_done', $pick('report'));
        default: {   // sanction
            $do = (string)($v['do'] ?? '');
            if (!in_array($do, GCE_SANCTIONS, true)) throw new GidError('Unbekannte Aktion.');
            return rm_mod($who, $room, $do, $pick('vrc_id', 'id', 'minutes', 'note'));
        }
    }
}

/** Verlauf wie rm_enc_history, ohne Nachrichten blockierter Personen (beide Richtungen, wie in den Text-Kanälen) */
function gce_history(array $who, int $room, int $before, int $after, bool $quiet): array {
    for ($i = 0; ; $i++) {
        $o = rm_enc_history($who, $room, $before, $after, $quiet || $i > 0);
        $items = gid_filter_posts($who, $o['items']);
        if ($items || !$o['items'] || $i >= 4) break;   // Seite ganz ausgeblendet: weiterblättern, sonst bliebe der Verlauf dort hängen
        $ids = array_column($o['items'], 'id');
        if ($after > 0) $after = max($ids); else $before = min($ids);
    }
    $o['items'] = $items;
    return $o;
}

/** Aufgabe „gccare“: Fristen der Raum-Meldungen (encreport.php; läuft auch beim Melden und mit der Aufgabe „Aufräumen“) */
function gce_care(): int {
    if (setting('er_used', '0') === '1') { require_once __DIR__ . '/albums.php'; er_cleanup(); }
    return 0;
}
