<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 *** GhostBot auf Telegram: Beitritt zu 18+-Gruppen NUR mit Einladung über die Webseite (Besitzerin 2026-12-20) – eigene Umsetzung.
 * Details nur in CHANGELOG-NSFW.md. Studiert (nur Doku, kein fremder Code): Telegram Bot API, https://core.telegram.org/bots/api
 * („chat_join_request“, approveChatJoinRequest/declineChatJoinRequest, banChatMember/unbanChatMember, createChatInviteLink creates_join_request).
 *
 * Ablauf:
 *   1. Die Person schaltet sich hinter dem 18+-Tor der Webseite (g18_gate, frisch bei JEDER Anfrage: Sitzung der Webseite, zweiter Faktor,
 *      Verified 18+, Opt-in …) für 1–24 Stunden frei (t18_unlock_start) – CSRF über guard_post in g18.php, Protokoll nur im 18+-Protokoll.
 *   2. Die 18+-Gruppen (Umgebung GN_BOT_TELEGRAM_CHATS18, beim Bot TELEGRAM_ADULT_CHATS) haben nur Einladungs-Links mit Beitrittsanfrage
 *      (creates_join_request). Der Bot fragt für jede Anfrage die Webseite (botapi „telegram.join18“, signiert): t18_decide_join.
 *   3. Der Bot fragt regelmäßig (5 min) und bei Ereignissen (Not-Aus, „Jetzt beenden“) nach, wer bleiben darf (botapi „telegram.members18“):
 *      t18_member_keep. Nein → Bot entfernt (ban + unban, damit später eine neue Anfrage geht). Ohne Antwort der Webseite: keine neuen
 *      Beitritte, niemand wird entfernt, bis die nächste Antwort da ist (fail closed für Beitritte).
 * Besitzerin: der Zeitablauf entfernt sie nicht (Ausnahme nur für den Zeitablauf); Not-Aus, Verified 18+, Bann usw. gelten auch für sie,
 * und Beitreten geht auch für sie nur mit gültiger Freischaltung.
 * Telegram-IDs werden nie angezeigt (auch der Person selbst nicht) und nie öffentlich ausgegeben. Gespeichert: nur die Freischaltung
 * (t18_unlock, Migration 27) – Mitgliedschaften kennt nur der Bot.
 */
require_once __DIR__ . '/tglogin.php';
require_once __DIR__ . '/ghost18.php';
require_once __DIR__ . '/botsso.php';

const T18_HOURS = [1, 3, 6, 12, 24];
const T18_DEFAULT_HOURS = 3;
const T18_GROUPS_SETTING = 't18_groups';   // {"<chat-id>": {"name": "…", "link": "https://t.me/+…"}} – nur die Besitzerin
const T18_MAX_IDS = 200;                   // höchstens so viele Telegram-IDs je Abfrage des Bots
const T18_LINK_RE = '#^https://t\.me/\+[A-Za-z0-9_\-]{8,64}$#';

function t18_now(): int { return (int)($GLOBALS['__t18_now'] ?? time()); }   // Tests: $GLOBALS['__t18_now']

/** Chat-IDs der 18+-Gruppen aus der Umgebung (GN_BOT_TELEGRAM_CHATS18: Zahlen-IDs oder @Namen, mit Komma) – leer = keine */
function t18_chat_ids(): array {
    $out = [];
    foreach (preg_split('/[\s,]+/', trim((string)getenv('GN_BOT_TELEGRAM_CHATS18'))) ?: [] as $x) {
        $x = strtolower(trim($x));
        if ((preg_match('/^-?\d{1,20}$/D', $x) || preg_match('/^@[a-z][a-z0-9_]{3,31}$/D', $x)) && !in_array($x, $out, true)) $out[] = $x;   // Liste, kein Schlüssel-Array (PHP macht Zahlen-Schlüssel zu int)
    }
    return $out;
}
/** ist dieser Chat eine 18+-Gruppe der Webseite? (ID oder @Name) */
function t18_chat_allowed(string $chatId, string $username = ''): bool {
    $ids = t18_chat_ids();
    if (!$ids || !preg_match('/^-?\d{1,20}$/D', $chatId)) return false;
    $u = strtolower(ltrim(trim($username), '@'));
    return in_array($chatId, $ids, true) || ($u !== '' && in_array('@' . $u, $ids, true));
}
/** Gruppen für die Anzeige: [[id, name, link]] – Namen/Links legt die Besitzerin fest, die IDs kommen nur aus der Umgebung */
function t18_groups(): array {
    $cfg = json_decode(setting(T18_GROUPS_SETTING, ''), true);
    $cfg = is_array($cfg) ? $cfg : [];
    $out = [];
    foreach (t18_chat_ids() as $n => $id) {
        $c = is_array($cfg[$id] ?? null) ? $cfg[$id] : [];
        $name = trim((string)($c['name'] ?? ''));
        $link = (string)($c['link'] ?? '');
        $out[] = [$id, $name !== '' ? $name : 'Gruppe ' . ($n + 1), preg_match(T18_LINK_RE, $link) ? $link : ''];
    }
    return $out;
}
/** darf Gruppen einrichten? Besitzerin oder RootAdmin (Hauptregel 2026-12-19) – immer zusätzlich hinter dem Tor */
function t18_can_config(?array $me): bool {
    try { return acc18_is_owner($me) || ($me && empty($me['preview']) && function_exists('roles_is_superuser') && roles_is_superuser($me)); } catch (Throwable $e) { return false; }
}
/** Namen und Einladungs-Links setzen – nur Besitzerin/RootAdmin hinter dem Tor. $in = ['name' => [id => …], 'link' => [id => …]] */
function t18_groups_set(?array $me, array $in): int {
    if (!t18_can_config($me) || g18_gate($me) !== '') throw new G18Error('Nur die Besitzerin darf die Gruppen einrichten.');
    $names = is_array($in['name'] ?? null) ? $in['name'] : []; $links = is_array($in['link'] ?? null) ? $in['link'] : [];
    $cfg = [];
    foreach (t18_chat_ids() as $id) {
        $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string)($names[$id] ?? ''))), 0, 60);
        $link = trim((string)($links[$id] ?? ''));
        if ($link !== '' && !preg_match(T18_LINK_RE, $link)) throw new G18Error('Einladungs-Link ungültig – nur https://t.me/+… (Link mit Beitrittsanfrage).');
        if ($name !== '' || $link !== '') $cfg[$id] = ['name' => $name, 'link' => $link];
    }
    set_setting(T18_GROUPS_SETTING, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    g18_log('Telegram 18+: Gruppen eingerichtet', $me, (string)count($cfg));
    return count($cfg);
}

// ---------------------------------------------------------------- Freischaltung je Person (Migration 27: t18_unlock)

function t18_row(int $uid): ?array {
    $st = site_db()->prepare('SELECT * FROM t18_unlock WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}
/** Sekunden bis zum Ende der Freischaltung (0 = keine). Fehler → 0 (fail closed) */
function t18_left(int $uid, ?int $now = null): int {
    try {
        $r = t18_row($uid);
        if (!$r || (int)$r['ended'] > 0) return 0;
        return max(0, (int)$r['valid_until'] - ($now ?? t18_now()));
    } catch (Throwable $e) { return 0; }
}
/**
 * Freischalten für $hours Stunden. Nur mit bestandenem 18+-Tor (bei JEDER Anfrage neu geprüft), ohne Not-Aus (auch nicht für die
 * Besitzerin) und mit verknüpftem Telegram. Liefert das Ende (Unix-Zeit). Wirft G18Error.
 */
function t18_unlock_start(?array $me, int $hours, ?int $now = null): int {
    $now = $now ?? t18_now();
    if (($why = g18_gate($me)) !== '') throw new G18Error(g18_reason_text($why));
    if (nx_panic_on()) throw new G18Error(g18_reason_text('panik'));
    if (!in_array($hours, T18_HOURS, true)) throw new G18Error('Bitte eine der angebotenen Zeiten wählen.');
    $uid = (int)$me['id'];
    if (!tgl_link_of($uid)) throw new G18Error('Verknüpfe zuerst dein Telegram-Konto mit deiner GhostID.');
    if (!t18_chat_ids()) throw new G18Error('Es sind noch keine Telegram-Gruppen eingerichtet.');
    $until = $now + $hours * 3600;
    $db = site_db();
    // erst nachsehen, dann UPDATE oder INSERT: MySQL meldet bei unveränderten Werten rowCount() 0 (kein FOUND_ROWS) – doppelter Klick sonst Fehler
    if (t18_row($uid)) $db->prepare('UPDATE t18_unlock SET valid_until = ?, hours = ?, created = ?, ended = 0 WHERE user_id = ?')->execute([$until, $hours, $now, $uid]);
    else $db->prepare('INSERT INTO t18_unlock (user_id, valid_until, hours, created, ended) VALUES (?, ?, ?, ?, 0)')->execute([$uid, $until, $hours, $now]);
    g18_log('Telegram 18+: freigeschaltet', $me, $hours . ' h');
    return $until;
}
/** Freischaltung beenden – geht immer (Schutz steigt). Sagt dem Bot sofort Bescheid (best effort; sonst beim nächsten Abgleich). */
function t18_unlock_end(?array $me, string $why = 'selbst beendet', bool $push = true): bool {
    if (!$me || empty($me['id'])) return false;
    $st = site_db()->prepare('UPDATE t18_unlock SET ended = ? WHERE user_id = ? AND ended = 0');
    $st->execute([t18_now(), (int)$me['id']]);
    $done = $st->rowCount() > 0;
    if ($done) {
        g18_log('Telegram 18+: Freischaltung beendet', $me, $why);
        if ($push) t18_bot_sync();
    }
    return $done;
}
/** Telegram unter „Mein Konto“ getrennt: Freischaltung beenden und den Bot sofort abgleichen lassen (sonst erst nach bis zu 5 Minuten) */
function t18_on_unlink(?array $me): void {
    if (!$me || empty($me['id']) || !t18_chat_ids()) return;
    if (!t18_unlock_end($me, 'Telegram getrennt')) t18_bot_sync();
}
/** Bot sofort abgleichen lassen (siteapi „tg18_sync“) – Fehler egal, der Bot fragt ohnehin alle 5 Minuten */
function t18_bot_sync(): void {
    try { require_once __DIR__ . '/botlink.php'; if (botlink_ready()) botlink_call('tg18_sync', []); } catch (Throwable $e) { /* best effort */ }
}

// ---------------------------------------------------------------- Entscheidungen für den Bot (über botapi, signiert)

/**
 * Darf diese Telegram-ID (jetzt) in den 18+-Gruppen sein? '' = ja, sonst Grund-Kennung. Fail closed.
 * $join: Beitritt (Freischaltung immer nötig) · sonst Mitgliedschaft (Besitzerin: Zeitablauf zählt nicht).
 */
function t18_person_reason(int $tgId, bool $join, ?int $now = null): array {
    try {
        if (nx_panic_on()) return ['panik', null];
        if ($tgId <= 0) return ['nicht_verknuepft', null];
        $u = ghostid_by_telegram($tgId);   // nur aktive, nicht abgelaufene Konten
        if (!$u) return ['nicht_verknuepft', null];
        $u = user_load((int)$u['id']);
        if (!$u || !(int)$u['active'] || user_expired($u)) return ['gesperrt', $u];
        if (g18_banned((int)$u['id'])) return ['gebannt', $u];   // Bann-Liste nicht lesbar → gebannt
        if (acc18_excluded($u)) return ['dienst', $u];
        if (!botsso_verified18($u)) return ['alter', $u];         // Verified 18+, NSFW-Schalter, Ein-Klick-Privat, Not-Aus
        $owner = acc18_is_owner($u);
        if (!$owner && !in_array(G18_PERM, roles_user_permissions((int)$u['id']), true)) return ['recht', $u];
        if (!g18_optin_on((int)$u['id'])) return ['optin', $u];
        if (t18_left((int)$u['id'], $now) <= 0 && ($join || !$owner)) return ['freischaltung', $u];
        return ['', $u];
    } catch (Throwable $e) {
        error_log('telegram18: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return ['fehler', null];
    }
}
/** Wartungsmodus aktiv? (gleiche Bedingung wie im Rest der Seite: Schalter + Zeitfenster) */
function t18_maintenance(): bool { return setting('maintenance', '0') === '1' && function_exists('maintenance_window_active') && maintenance_window_active(); }
/** Beitrittsanfrage: annehmen? (nur 18+-Gruppen der Webseite) → ['approve' => bool, 'reason' => Kennung] */
function t18_decide_join(int $tgId, string $chatId, string $chatUser = '', ?int $now = null): array {
    if (!t18_chat_allowed($chatId, $chatUser)) return ['approve' => false, 'reason' => 'gruppe'];
    [$why, $u] = t18_person_reason($tgId, true, $now);
    if ($u) g18_log('Telegram 18+: Beitrittsanfrage ' . ($why === '' ? 'angenommen' : 'abgelehnt'), $u, $why === '' ? 'ja' : $why, $why === '' ? 'info' : 'warn');
    return ['approve' => $why === '', 'reason' => $why];
}
/** Abgleich: welche dieser Telegram-IDs dürfen bleiben? → ['keep' => [ids], 'remove' => [ids]] (unbekannt/ungültig → entfernen) */
function t18_member_keep(array $ids, ?int $now = null): array {
    $keep = []; $remove = [];
    foreach (array_slice(array_values(array_unique(array_map(fn($x) => is_scalar($x) ? (string)$x : '', $ids))), 0, T18_MAX_IDS) as $id) {
        if (!preg_match('/^[1-9]\d{0,15}$/D', $id)) continue;
        [$why, $u] = t18_person_reason((int)$id, false, $now);
        if ($why === '') $keep[] = $id;
        else {
            $remove[] = $id;
            if ($u && $why !== 'panik') g18_log('Telegram 18+: aus den Gruppen entfernen', $u, $why);
        }
    }
    return ['keep' => $keep, 'remove' => $remove];
}
/** deutscher Text zu einer Grund-Kennung (für den Bot und die Karte – ohne 18+-Inhalt) */
function t18_reason_text(string $why): string {
    return [
        'gruppe' => 'Diese Gruppe ist nicht für Einladungen über die Webseite eingerichtet.',
        'nicht_verknuepft' => 'Dein Telegram-Konto ist mit keiner GhostID verknüpft.',
        'freischaltung' => 'Keine aktive Freischaltung – schalte dich auf der Webseite frei und frage dann erneut an.',
        'wartung' => 'Die Webseite ist gerade in Wartung – bitte später erneut anfragen.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? g18_reason_text($why);
}

// ---------------------------------------------------------------- Karte in der 18+-Zentrale (nur nach bestandenem Tor aufrufen)

function t18_left_text(int $sec): string {
    $h = intdiv($sec, 3600); $m = intdiv($sec % 3600, 60);
    return ($h > 0 ? $h . ' h ' : '') . $m . ' min';
}
function t18_zentrale_card(array $me, array $st): string {
    $uid = (int)$me['id'];
    $link = tgl_link_of($uid);
    $groups = t18_groups();
    $left = t18_left($uid);
    $owner = t18_can_config($me);
    $h = '<section class="panel sz-xl" id="g18tg" aria-labelledby="g18tgh"><h3 id="g18tgh"><span aria-hidden="true">' . gn_ui('senden') . '</span> <span>Telegram 18+</span></h3>'
        . '<p>' . g18_text_html('zentrale_telegram', $st) . '</p>';
    // verknüpftes Telegram (nur Name/Benutzername – nie die Telegram-ID)
    if ($link) {
        $who = trim((string)$link['name']) . ((string)$link['username'] !== '' ? ' (@' . (string)$link['username'] . ')' : '');
        $h .= '<p class="g18-row"><span>Verknüpft:</span> <strong data-no-i18n>' . e($who !== '' ? $who : 'Telegram') . '</strong></p>';
    } elseif (tgl_ready()) {
        $h .= '<p class="g18-row"><span>Noch kein Telegram verknüpft.</span> <a class="btn btn-sm" href="auth-telegram.php?go=link">Telegram verknüpfen</a></p>';
    } else {
        $h .= '<p class="g18-small">Die Anmeldung mit Telegram ist auf dieser Webseite noch nicht eingerichtet.</p>';
    }
    // Gruppen
    if (!$groups) $h .= '<p class="g18-small">Es sind noch keine Telegram-Gruppen eingerichtet.</p>';
    else {
        $h .= '<ul class="g18-list">';
        foreach ($groups as [$id, $name, $inv]) {
            $h .= '<li><span data-no-i18n>' . e($name) . '</span>'
                . ($left > 0 && $link && $inv !== '' ? ' – <a href="' . e($inv) . '" rel="noopener noreferrer" target="_blank">Beitritt anfragen</a>' : '') . '</li>';
        }
        $h .= '</ul>';
    }
    // Freischaltung
    if ($left > 0) {
        $h .= '<p class="g18-row" role="status"><span>Freigeschaltet bis</span> <strong data-no-i18n>' . e(date('d.m.Y H:i', t18_now() + $left)) . '</strong> <span data-no-i18n>(' . e(t18_left_text($left)) . ')</span></p>'
            . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_tg_end"><input type="hidden" name="s" value="zentrale">'
            . '<button type="submit" class="btn btn-sm">Jetzt beenden</button></form>';
    } elseif ($link && $groups) {
        $opt = '';
        foreach (T18_HOURS as $hh) $opt .= '<option value="' . $hh . '"' . ($hh === T18_DEFAULT_HOURS ? ' selected' : '') . '>' . $hh . ' h</option>';
        $h .= '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_tg_unlock"><input type="hidden" name="s" value="zentrale">'
            . '<div class="g18-row"><label>Dauer <select name="hours">' . $opt . '</select></label>'
            . '<button type="submit" class="btn btn-sm btn-gold">Freischalten</button></div>'
            . '<p class="g18-small">Danach im Einladungs-Link „Beitritt anfragen“ – der GhostBot nimmt die Anfrage nur in dieser Zeit an. Läuft sie ab, entfernt der Bot dich wieder aus den Gruppen (eine neue Anfrage geht später).</p></form>';
    }
    // Datenschutz (nur hinter dem Tor)
    $h .= '<details class="g18-details"><summary>Datenschutz</summary>'
        . '<p class="g18-small">Gespeichert werden nur die Verknüpfung deines Telegram-Kontos mit deiner GhostID (Anmeldung mit Telegram) und Beginn und Ende deiner Freischaltung. '
        . 'Bei einer Beitrittsanfrage fragt der GhostBot die Webseite, ob du gerade freigeschaltet bist; die Antwort ist nur ja oder nein. '
        . 'Der Bot merkt sich, wen er in die Gruppen gelassen hat, damit er nach dem Ende wieder entfernen kann. '
        . 'Deine Telegram-ID wird nirgends angezeigt. Ereignisse stehen nur im geschützten 18+-Protokoll. Trennst du Telegram unter „Mein Konto“, gibt es keinen Beitritt mehr.</p></details>';
    // Einrichtung (nur die Besitzerin)
    if ($owner && $groups) {
        $rows = '';
        foreach ($groups as $n => [$id, $name, $inv]) {
            $rows .= '<div class="g18-row"><label>Name ' . ($n + 1) . ' <input type="text" name="name[' . e($id) . ']" maxlength="60" value="' . e($name) . '"></label>'
                . '<label>Einladungs-Link <input type="url" name="link[' . e($id) . ']" maxlength="100" placeholder="https://t.me/+…" value="' . e($inv) . '"></label></div>';
        }
        $h .= '<details class="g18-details"><summary>Gruppen einrichten (nur du)</summary>'
            . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_tg_groups"><input type="hidden" name="s" value="zentrale">' . $rows
            . '<p class="g18-small">Die Gruppen selbst kommen aus der Server-Einstellung (ghostnode secrets → GN_BOT_TELEGRAM_CHATS18). Einladungs-Links nur mit „Beitrittsanfrage“ anlegen.</p>'
            . '<button type="submit" class="btn btn-sm">Speichern</button></form></details>';
    }
    return $h . '</section>';
}
