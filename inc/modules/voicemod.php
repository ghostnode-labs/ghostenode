<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostVoice: Moderation aus der Zentrale (Reiter „🔇 Sprach-Moderation“, inc/admin/voicemod_tab.php).
 * Befehle gehen über voice_commands an den Sprachdienst (Ablauf: gcvoicelive.php), Sprach-Sperren über voice_locks
 * (Prüfung für die ganze Person: gcvoice.php gv_blocking_lock).
 *
 * Wer was sieht: nur Kanäle, die die moderierende Person selbst betreten darf; 18+-Kanäle nur mit wirksamem 🔞 18+-Moderator
 * (adult_mod_ok). Alles andere hinterlässt keine Spur – keine Zeile, keine Zahl, keine eigene Fehlermeldung.
 * Dafür merken voice_commands.src_channel und .adult sowie voice_locks.adult den Zusammenhang (voice.php, Migration 3).
 */
require_once __DIR__ . '/gcvoice.php';
require_once __DIR__ . '/gcvoicelive.php';
require_once __DIR__ . '/age18acc.php';
require_once __DIR__ . '/../core/logs.php';

const VM_PERMS = ['voice.moderate', 'voice.admin'];
const VM_OPS = ['mute' => '🔇 Stumm schalten', 'unmute' => '🔊 Stumm aufheben', 'move' => '↪ Verschieben', 'kick' => '⏏ Hinauswerfen', 'text' => '✉ Nachricht', 'lock' => '🔒 Sprach-Sperre', 'unlock' => '🔓 Sperre aufheben'];
const VM_DURATIONS = ['1h' => [3600, '1 Stunde'], '24h' => [86400, '24 Stunden'], '7d' => [604800, '7 Tage'], 'open' => [0, 'bis Aufhebung']];
/** Ergebnis-Kürzel (voice_commands.result) in Klartext */
const VM_RESULTS = ['gone' => 'Person war nicht mehr verbunden', 'web' => 'im Browser nicht möglich', 'denied' => 'vom Sprachserver abgelehnt', 'channel' => 'Kanal nicht (mehr) vorhanden',
    'empty' => 'leere Nachricht', 'unknown' => 'Befehl unbekannt', 'error' => 'Fehler am Sprachserver', 'no_confirm' => 'keine Bestätigung – unklar, ob ausgeführt'];
const VM_GONE = 'Diese Person ist nicht (mehr) verbunden.';
const VM_REFUSED = 'Diese Aktion ist bei dieser Person nicht möglich (du selbst, die Besitzerin oder eine gleich hohe oder höhere Rolle).';

function vm_may(?array $me): bool {
    return $me !== null && array_intersect(VM_PERMS, empty($me['preview']) ? wa_permissions($me) : (array)$me['permissions']) !== [];   // Vorschau: Rechte der Rolle
}

/** user_load je Konto nur einmal, solange eine Liste geladen ist (gv_person_prime) – vor einer Aktion immer frisch */
function vm_user(int $uid): ?array {
    if (!isset($GLOBALS['__gv_person'])) return user_load($uid);
    if (!array_key_exists($uid, $GLOBALS['__gv_users'] ?? [])) $GLOBALS['__gv_users'][$uid] = user_load($uid);
    return $GLOBALS['__gv_users'][$uid];
}

/**
 * Darf $actor gegen das Konto $uid handeln? Gilt für die ganze Person (eine Sperre trifft alle ihre Konten):
 * nie man selbst, nie die Besitzerin; Besitzerin/RootAdmin ohne Rangprüfung; sonst nur mit höherem Rang als jedes Konto der Person.
 * RootAdmin-Konten trifft nur die Besitzerin oder ein RootAdmin. Nicht prüfbar → nein.
 */
function vm_can_target(array $actor, int $uid): bool {
    if ($uid <= 0 || empty($actor['id']) || !empty($actor['preview'])) return false;
    try {
        $person = gv_person_uids($uid);
        if (in_array((int)$actor['id'], $person, true) || in_array(auth_owner_id(), $person, true)) return false;
        if (roles_is_owner($actor)) return true;
        $mine = roles_rank($actor);
        foreach ($person as $p) {
            if (($u = vm_user($p)) && (roles_is_superuser($u) || roles_rank($u) >= $mine)) return false;
        }
        return true;
    } catch (Throwable $e) { error_log('voicemod: Rang nicht prüfbar (' . get_class($e) . ')'); return false; }
}

/** Was die moderierende Person sehen darf: ['all' => alle Kanäle, 'seen' => [Kanal-ID => true], 'adult' => 18+-Moderator wirksam] */
function vm_sight(array $me): array {
    vo_schema();
    $adult = adult_mod_ok($me);
    if (empty($me['preview'])) $ctx = vo_user_ctx($me);
    else {   // „Ansicht als Rolle“: nur, was diese Rolle sähe – keine eigenen Rollen, Clubs oder Gruppen
        $admin = in_array('voice.admin', (array)$me['permissions'], true);
        $ctx = ['groups' => array_merge(['gn_user', 'gn_role_' . (int)$me['role_id']], $admin ? ['gn_admin'] : []), 'v18' => false, 'admin' => $admin];
    }
    $seen = [];
    foreach (vo_visible($ctx['groups'], $ctx['v18'] && $adult, $ctx['admin']) as $c) $seen[(int)$c['id']] = true;
    return ['all' => vo_channels_all(), 'seen' => $seen, 'adult' => $adult];
}
/** channel 0 = Eingangsbereich (Wurzel des Sprachservers: nur durchgehen, nie 18+) */
function vm_sees(array $sight, int $channel): bool { return $channel === 0 || isset($sight['seen'][$channel]); }
function vm_is_adult(array $sight, int $channel): bool { return isset($sight['all'][$channel]) && vo_is_adult($sight['all'][$channel], $sight['all']); }

/** Verbundene Personen in sichtbaren Kanälen: Konto-Nummer => Anwesenheits-Zeile */
function vm_present(array $sight): array {
    return array_filter(gv_presence(), fn($p) => vm_sees($sight, $p['channel_id']));
}

/** Kanäle, in die $uid verschoben werden kann: sichtbar für die Moderation UND von der Zielperson betretbar → [id => Name] */
function vm_move_targets(array $sight, int $uid, int $current, string $client = ''): array {
    $u = vm_user($uid);
    if (!$u) return [];
    $ctx = vo_user_ctx($u);
    $out = [];
    // fremde Programme bekommen nie 18+ (auch nicht durch Verschieben; der Dienst lehnt es ebenfalls ab)
    foreach (vo_visible($ctx['groups'], $ctx['v18'] && $client !== 'mumble', $ctx['admin']) as $c) {
        if ((int)$c['id'] !== $current && (int)$c['mumble_id'] >= 0 && isset($sight['seen'][(int)$c['id']])) $out[(int)$c['id']] = (string)$c['name'];
    }
    return $out;
}

/** Aktive Sprach-Sperren, die die Moderation sehen darf (neueste zuerst) */
function vm_locks(array $sight): array {
    $rows = array_values(array_filter(gv_active_locks(), fn($l) => !(int)$l['adult'] || $sight['adult']));
    usort($rows, fn($a, $b) => [(int)$b['created'], (int)$a['user_id']] <=> [(int)$a['created'], (int)$b['user_id']]);
    return $rows;
}

/** Letzte Befehle, die nur sichtbare Kanäle betreffen */
function vm_recent(array $sight, int $max = 20): array {
    gv_commands_expire();
    $rows = vo_db()->query('SELECT c.id, c.created, c.by_id, c.action, c.user_id, c.channel_id, c.src_channel, c.adult, c.reason, c.state, c.result,
        u.username, u.display_name, b.username AS by_username, b.display_name AS by_display FROM voice_commands c
        LEFT JOIN users u ON u.id = c.user_id LEFT JOIN users b ON b.id = c.by_id ORDER BY c.id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if (((int)$r['adult'] && !$sight['adult']) || !vm_sees($sight, (int)$r['src_channel']) || !vm_sees($sight, (int)$r['channel_id'])) continue;
        $out[] = $r;
        if (count($out) >= $max) break;
    }
    return $out;
}

function vm_reason(string $s): string {
    $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $s) ?? '') ?? '');
    $n = mb_strlen($s);
    if ($n < 3 || $n > 200) throw new InvalidArgumentException('Bitte einen Grund mit 3 bis 200 Zeichen angeben.');
    return $s;
}

/** Befehl anlegen (state „new“ – der Sprachdienst holt ihn ab) */
function vm_command(int $by, string $action, int $uid, int $session, int $channel, int $src, string $reason, bool $adult): int {
    $db = vo_db();
    $db->prepare('INSERT INTO voice_commands (created, by_id, action, user_id, session, channel_id, src_channel, reason, adult) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([time(), $by, $action, $uid, $session, $channel, $src, $reason, $adult ? 1 : 0]);
    return (int)$db->lastInsertId();
}

/**
 * In voice_audit nie Namen oder Nummern Dritter und nie der Grund; das Webseiten-Protokoll pseudonymisiert beim Löschen.
 * 18+-Zusammenhang: nur ins geschützte 18+-Protokoll (dort mit Grund) – in den allgemeinen Protokollen wäre schon die Zeile eine Spur.
 */
function vm_log(array $me, string $op, int $uid, string $detail, string $reason, bool $adult): void {
    $what = 'Sprach-Moderation: ' . trim(preg_replace('/^\P{L}+/u', '', VM_OPS[$op]) ?? $op);
    $level = in_array($op, ['lock', 'unlock'], true) ? 'security' : ($op === 'kick' ? 'warn' : 'info');
    if ($adult) { log_record_nsfw($what, ['actor_id' => (int)$me['id'], 'actor' => (string)($me['username'] ?? ''), 'target' => 'gn_' . $uid, 'detail' => $detail . ' · Grund: ' . $reason, 'level' => $level]); return; }
    vo_audit((int)$me['id'], 'mod_' . $op, $detail);
    audit($what, 'Ziel gn_' . $uid . ' · Grund: ' . $reason, $level, $me);
}

/**
 * Eine Aktion der Moderation. $in: op (VM_OPS), uid, reason, channel (move), duration (lock). Rückgabe: Meldung für die Zentrale.
 * InvalidArgumentException = abgelehnt, nichts geändert.
 */
function vm_act(array $me, array $in): string {
    vo_schema();
    if (!empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if (!vm_may($me)) throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „Sprachräume moderieren“.');
    $op = (string)($in['op'] ?? '');
    if (!isset(VM_OPS[$op])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $uid = (int)($in['uid'] ?? 0);
    $reason = vm_reason((string)($in['reason'] ?? ''));
    $by = (int)$me['id'];
    $sight = vm_sight($me);

    if ($op === 'unlock') {
        $rows = array_column(vm_locks($sight), null, 'user_id');
        if (!isset($rows[$uid])) throw new InvalidArgumentException('Für diese Person gibt es keine Sprach-Sperre (mehr).');
        if (!vm_can_target($me, $uid)) throw new InvalidArgumentException(VM_REFUSED);
        $ids = gv_person_uids($uid);   // ganze Person: sonst sperrt ein Zweitkonto weiter
        $st = vo_db()->prepare('DELETE FROM voice_locks WHERE user_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')' . ($sight['adult'] ? '' : ' AND adult = 0'));
        $st->execute($ids);
        vm_log($me, $op, $uid, 'Sprach-Sperre aufgehoben', $reason, (bool)(int)$rows[$uid]['adult']);
        return 'Sprach-Sperre aufgehoben – das wirkt spätestens nach einer Minute.';   // erst der nächste Abgleich sagt es dem Dienst; nicht „kann sich wieder verbinden“: eine verborgene Sperre an einem Zweitkonto kann weiter gelten
    }

    // Sichtbarkeit zuerst: für unsichtbare Kanäle dieselbe Antwort wie für „nicht verbunden“
    $present = vm_present($sight);
    if (!isset($present[$uid]) || !user_load($uid)) throw new InvalidArgumentException(VM_GONE);
    if (!vm_can_target($me, $uid)) throw new InvalidArgumentException(VM_REFUSED);
    $p = $present[$uid];
    $src = $p['channel_id'];
    $adult = vm_is_adult($sight, $src);

    if ($op === 'move') {
        if ($p['client'] === 'web') throw new InvalidArgumentException('Im Browser ist Verschieben nicht möglich – die Sitzung würde enden.');
        $to = (int)($in['channel'] ?? 0);
        if (!isset(vm_move_targets($sight, $uid, $src, $p['client'])[$to])) throw new InvalidArgumentException('In diesen Kanal kann die Person nicht verschoben werden.');
        $adult = $adult || vm_is_adult($sight, $to);
        $id = vm_command($by, 'move', $uid, $p['session'], $to, $src, $reason, $adult);
        vm_log($me, $op, $uid, 'Befehl #' . $id, $reason, $adult);
    } elseif ($op === 'lock') {
        $duration = (string)($in['duration'] ?? '');
        if (!isset(VM_DURATIONS[$duration])) throw new InvalidArgumentException('Bitte eine Dauer wählen.');
        [$secs, $label] = VM_DURATIONS[$duration];
        if (!$sight['adult'] && array_filter(gv_active_locks(), fn($l) => (int)$l['user_id'] === $uid && (int)$l['adult'])) throw new InvalidArgumentException(VM_GONE);   // verborgene Sperre nie überschreiben
        vo_db()->prepare('INSERT INTO voice_locks (user_id, until, reason, by_id, created, adult) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(user_id) DO UPDATE SET until = excluded.until, reason = excluded.reason, by_id = excluded.by_id, created = excluded.created, adult = excluded.adult, gone = 0')
            ->execute([$uid, $secs ? time() + $secs : 0, $reason, $by, time(), $adult ? 1 : 0]);
        // alle Konten der Person: offene Einmal-Codes ungültig, verbundene hinaus (session 0 = jede Sitzung)
        $all = gv_presence();
        $id = 0;
        foreach (gv_person_uids($uid) as $other) {
            vo_tokens_revoke_open($other);
            if ($other === $uid || isset($all[$other])) { $from = $other === $uid ? $src : $all[$other]['channel_id']; $n = vm_command($by, 'kick', $other, 0, 0, $from, $reason, $adult || vm_is_adult($sight, $from)); }
            if ($other === $uid) $id = $n;
        }
        vm_log($me, $op, $uid, 'Sperre ' . $label . ', Befehl #' . $id, $reason, $adult);
        return 'Sprach-Sperre gesetzt (' . $label . '). Die Person wird getrennt und kann sich so lange nicht verbinden.';
    } else {
        $id = vm_command($by, $op, $uid, $p['session'], 0, $src, $reason, $adult);
        vm_log($me, $op, $uid, 'Befehl #' . $id, $reason, $adult);
    }
    return 'Befehl an den Sprachdienst übergeben – das Ergebnis steht unter „Letzte Aktionen“.' . ($op === 'mute' ? ' Stumm gilt nur bis zum Neuverbinden.' : '');
}
