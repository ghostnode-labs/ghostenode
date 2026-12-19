<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📣 GhostChat-Ankündigungs-Bot: Neuigkeiten der Webseite (neue Releases, kommende öffentliche Club-Events, neue öffentliche VRChat-Poster,
 * Störungen/Wiederherstellung der Status-Seite) erscheinen automatisch als kurze deutsche Mitteilung (Matrix m.notice) in EINEM GhostChat-Raum.
 *
 * Weg (Entscheidung): die Webseite postet NIE selbst. Das Token des Systemkontos (gnsystem, MX_ADMIN_TOKEN) liegt nur root-lesbar auf dem Server
 * und darf die Webseite nicht lesen. Darum Auftrags-Ablage („Spool“, Muster wie GhostVPN-Entzug): die Webseite legt je Mitteilung eine kleine
 * JSON-Datei in $spool (Standard /var/lib/ghostnode/chatann-spool, root:Web-Benutzer 0770); der Root-Dienst (server/module/72-matrixank.sh,
 * Timer „ghostnode matrix ank auto“, jede Minute) prüft sie ein zweites Mal streng und sendet sie als gnsystem. Umgekehrt schreibt der Root-Dienst
 * die wählbaren Räume nach $rooms (/var/lib/ghostnode/matrix-raeume.json, 0640 root:Web-Benutzer) – nur normale, unverschlüsselte Räume des
 * Systemkontos, nie 🔞-Räume/-Space (Ausschluss-Liste + Zustandsereignis), nie Spaces.
 *
 * Harte Regeln: nie 18+ (nie in 🔞-Räume – mx_bridge_allowed + Raumliste des Servers; keine 🔞-/NSFW-Texte, -Clubs oder -Seiten), Not-Aus/Panik und
 * Wartung der Webseite halten ALLES an (auch der Server prüft den Not-Aus), je Art höchstens N Mitteilungen je Lauf, jede Mitteilung genau einmal
 * (Merker je Eintrag), alles im Audit, Fehler werden protokolliert und stürzen nie ab. Beim Einschalten einer Art gilt der aktuelle Stand als
 * „gesehen“ (keine Flut alter Einträge). Gelesen (nichts übernommen): Matrix Client-Server-API „m.notice“ / „org.matrix.custom.html“.
 */
require_once __DIR__ . '/matrix.php';

const CA_KINDS = ['release' => ['🚀', 'Neue Releases'], 'event' => ['📅', 'Kommende Events (öffentliche Clubs)'], 'poster' => ['🖼️', 'Neue öffentliche Poster'], 'status' => ['🩺', 'Störungen und Wiederherstellung (Status)']];
const CA_SEEN_MAX = 400;       // gemerkte Einträge je Art
const CA_SPOOL_MAX = 40;       // so viele offene Aufträge höchstens (holt der Server nicht ab, wird nichts nachgelegt)
const CA_MAX_PER_RUN = 5;      // Obergrenze der Einstellung „je Art und Lauf“
const CA_ADULT_RX = '/🔞|\b18\s*\+|\bnsfw\b|\bnsfl\b|\bnude|\bnackt|\blewd|\bporn|\bhentai|\bexplicit\b|\berotik|\bfetisch|\bfetish|\bkink|\bxxx\b|\br18\b|\badult\b|\bdaten18\b|\bghoststrip|\bdarkroom|\bsexuell|\*\*\*/iu';

function ca_spool_dir(): string { return defined('CA_SPOOL') ? (string)CA_SPOOL : '/var/lib/ghostnode/chatann-spool'; }
function ca_rooms_file(): string { return defined('CA_ROOMS_FILE') ? (string)CA_ROOMS_FILE : '/var/lib/ghostnode/matrix-raeume.json'; }

/** Text auf 18+-Merkmale prüfen (nie posten) */
function ca_text_adult(string $s): bool { return (bool)preg_match(CA_ADULT_RX, $s); }

/** Adresse: nur https, keine Anführungszeichen/Klammern/Leerzeichen, nie aus einem 18+-Bereich */
function ca_url_ok(string $u): bool {
    if (strlen($u) > 300 || !preg_match('#^https://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?(/[A-Za-z0-9._~:/?\#@!$&()*+,;=%-]*)?$#i', $u)) return false;
    $l = strtolower(rawurldecode($u));
    foreach (['nsfw.php', 'daten18.php', 'regeln18.php'] as $p) if (strpos($l, $p) !== false) return false;
    return !preg_match('#/(nsfw|adult|18plus|r18)(/|\.|$)#', $l);
}

/** Einstellungen: ['room' => Raum-ID oder '', 'on' => [Art => bool], 'max' => 1…5] */
function ca_cfg(): array {
    $on = [];
    foreach (array_keys(CA_KINDS) as $k) $on[$k] = setting('chatann_on_' . $k, '') === '1';
    $room = setting('chatann_room', '');
    return ['room' => ch18_room_id_ok_safe($room) ? $room : '', 'on' => $on, 'max' => max(1, min(CA_MAX_PER_RUN, (int)setting('chatann_max', '2')))];
}
function ch18_room_id_ok_safe(string $id): bool {
    try { require_once __DIR__ . '/chat18.php'; return ch18_room_id_ok($id); } catch (Throwable $e) { return false; }
}

/** Grund, warum gerade nichts gesendet wird – '' = frei */
function ca_paused_reason(): string {
    if (setting('discord_nsfw_off', '') === '1') return 'Not-Aus der Webseite ist aktiv.';
    if (setting('maintenance', '0') === '1' && (!function_exists('maintenance_window_active') || maintenance_window_active())) return 'Wartungsmodus ist aktiv.';
    if (mx_host() === '') return 'GhostChat ist auf diesem Server nicht eingerichtet.';
    return '';
}

/**
 * Wählbare Zielräume (Stand des Root-Dienstes) → ['rooms' => [[id, name]], 'why' => '', 'age' => Sekunden].
 * Jeder Raum wird hier noch einmal geprüft (gültige ID, nicht 🔞, Name ohne 18+-Merkmale). Datei fehlt/alt/ungültig → leer (fail closed).
 */
function ca_rooms_info(?int $now = null): array {
    $now = $now ?? time();
    $f = ca_rooms_file();
    clearstatcache(true, $f);
    if (!@is_file($f) || @is_link($f) || (int)@filesize($f) > 300000) return ['rooms' => [], 'why' => 'Der Server hat noch keine Raumliste geliefert (Timer „ghostnode matrix ank“ läuft jede Minute).', 'age' => -1];
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j) || ($j['v'] ?? 0) !== 1 || !is_array($j['raeume'] ?? null) || !is_int($j['zeit'] ?? null)) return ['rooms' => [], 'why' => 'Raumliste des Servers ist ungültig.', 'age' => -1];
    $age = $now - $j['zeit'];
    if ($age > 3600 || $age < -300) return ['rooms' => [], 'why' => 'Raumliste des Servers ist älter als eine Stunde.', 'age' => $age];
    $out = [];
    foreach ($j['raeume'] as $r) {
        if (!is_array($r) || !is_string($r['id'] ?? null) || !is_string($r['name'] ?? null)) continue;
        $name = trim(preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', $r['name']) ?? '');
        if ($name === '' || mb_strlen($name) > 60 || !ch18_room_id_ok_safe($r['id']) || ca_text_adult($name) || !mx_bridge_allowed($r['id'])) continue;
        $out[$r['id']] = $name;
        if (count($out) >= 300) break;
    }
    return ['rooms' => $out, 'why' => '', 'age' => $age];
}
function ca_room_ok(string $id, ?int $now = null): bool { return $id !== '' && isset(ca_rooms_info($now)['rooms'][$id]); }

// ---------- Nachricht ----------
/** Mitteilung bauen: Klartext + HTML (alles escapt; nur <b>, <br>, <a href="https://…"> kommen vor) */
function ca_message(string $icon, string $title, array $lines, string $url): array {
    $plain = $icon . ' ' . $title; $html = '<b>' . htmlspecialchars($icon . ' ' . $title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b>';
    foreach ($lines as $l) {
        $l = trim(preg_replace('/[\x00-\x09\x0b-\x1f\x7f]+/u', ' ', (string)$l) ?? '');
        if ($l === '') continue;
        $plain .= "\n" . $l; $html .= '<br>' . htmlspecialchars($l, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    if (!ca_url_ok($url)) throw new RuntimeException('Adresse nicht erlaubt.');
    $plain .= "\n" . $url;
    $html .= '<br><a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . htmlspecialchars(preg_replace('#^https://#', '', $url), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
    return ['body' => mb_substr($plain, 0, 1500), 'html' => $html];
}
function ca_clip(string $s, int $n): string { $s = trim(preg_replace('/\s+/u', ' ', $s) ?? ''); return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s; }
function ca_site(): string { require_once __DIR__ . '/me.php'; return me_site(); }

// ---------- Quellen: je Art eine Liste [ref, ts, max_age, msg] ----------
/** „### New in X“ der Release-Hinweise → bis zu 3 kurze Stichpunkte (ohne Links/Markdown, nie 18+) */
function ca_release_notes(string $body, string $v): array {
    $body = str_replace("\r", '', $body); $sec = $body;
    if (preg_match('/^#{2,4}\s*New in\s+v?' . preg_quote($v, '/') . '\b[^\n]*\n(.*?)(?=^#{1,4}\s|\z)/msi', $body, $m)) $sec = $m[1];
    elseif (preg_match('/^#{2,4}\s*New in\b[^\n]*\n(.*?)(?=^#{1,4}\s|\z)/msi', $body, $m)) $sec = $m[1];
    $out = [];
    foreach (explode("\n", $sec) as $l) {
        $l = trim($l);
        if (!preg_match('/^[-*+]\s+(.+)$/', $l, $m)) continue;
        $l = preg_replace(['/!\[[^\]]*\]\([^)]*\)/', '/\[([^\]]+)\]\([^)]*\)/', '#https?://\S+#'], ['', '$1', ''], $m[1]);
        $l = trim(str_replace(['**', '__', '`'], '', (string)$l));
        if ($l === '' || ca_text_adult($l)) continue;
        $out[] = '• ' . ca_clip($l, 140);
        if (count($out) >= 3) break;
    }
    return $out;
}
function ca_collect_release(?callable $fetch = null): array {
    require_once __DIR__ . '/releases.php';
    $out = [];
    foreach (REL_PROJECTS as $id => [$icon, $name, , , $page]) {
        $rel = array_values(array_filter(rel_fetch($id, $fetch), fn($r) => empty($r['pre'])));
        $r = $rel[0] ?? null;
        if (!$r || !preg_match('/^\d+\.\d+\.\d+$/', (string)$r['v'])) continue;
        $ts = strtotime((string)$r['date']) ?: 0;
        $lines = ca_release_notes((string)($r['body'] ?? ''), (string)$r['v']);
        if (ca_text_adult($name)) continue;
        $out[] = ['ref' => 'release:' . $id . ':' . $r['v'], 'ts' => $ts, 'max_age' => 7 * 86400,
            'msg' => ca_message($icon, $name . ' ' . $r['v'] . ' ist da', $lines, ca_site() . '/' . ltrim($page, '/'))];
    }
    return $out;
}
function ca_collect_event(?callable $fetch = null): array {
    require_once __DIR__ . '/clubs.php';
    $out = []; $wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    foreach (cl_calendar(null, ['days' => 14])['items'] as $e) {   // ohne Anmeldung: nur gelistete, nicht-18+-Clubs, nie „nur Mitglieder“
        if (!empty($e['members_only']) || ($e['status'] ?? '') !== 'active') continue;
        $club = (string)($e['club']['name'] ?? '');
        if (ca_text_adult((string)$e['title'] . ' ' . $club . ' ' . (string)$e['place'] . ' ' . (string)$e['descr'])) continue;
        $starts = (int)$e['starts'];
        $lines = ['🗓 ' . $wd[(int)date('w', $starts)] . ', ' . date('d.m.Y · H:i', $starts) . ' Uhr'];
        if (trim((string)$e['place']) !== '') $lines[] = '📍 ' . ca_clip((string)$e['place'], 80);
        if ($club !== '') $lines[] = '👥 ' . ca_clip($club, 60);
        $out[] = ['ref' => 'event:' . (int)$e['id'], 'ts' => $starts, 'max_age' => 0, 'msg' => ca_message('📅', ca_clip((string)$e['title'], 100), $lines, ca_site() . '/events.php')];
    }
    return $out;
}
function ca_collect_poster(?callable $fetch = null): array {
    require_once __DIR__ . '/posters.php';
    $rows = ps_db()->query("SELECT i.id, i.title, i.created, i.visibility, s.slug, s.title AS slot_title, s.visibility AS slot_vis, s.format
        FROM images i JOIN slots s ON s.id = i.slot_id WHERE i.enabled = 1 AND s.enabled = 1 ORDER BY i.created DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $vis = $r['visibility'] === 'inherit' ? $r['slot_vis'] : $r['visibility'];
        $t = trim((string)($r['title'] !== '' ? $r['title'] : $r['slot_title']));
        if ($vis !== 'public' || !ps_slug_ok((string)$r['slug']) || ca_text_adult($r['slot_title'] . ' ' . $r['title'])) continue;
        $url = ca_site() . '/p.php/' . rawurlencode((string)$r['slug']) . '.' . ($r['format'] === 'jpg' ? 'jpg' : 'png');
        $out[] = ['ref' => 'poster:' . (int)$r['id'], 'ts' => (int)$r['created'], 'max_age' => 7 * 86400, 'msg' => ca_message('🖼️', 'Neues VRChat-Poster' . ($t !== '' ? ': ' . ca_clip($t, 80) : ''), [], $url)];
    }
    return $out;
}
function ca_collect_status(?callable $fetch = null): array {
    require_once __DIR__ . '/status.php';
    $out = [];
    foreach ((array)st_load()['incidents'] as $i) {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($i['id'] ?? '')); $name = ca_clip((string)($i['name'] ?? ''), 60);
        $start = (int)($i['start'] ?? 0); $end = (int)($i['end'] ?? 0);
        if ($id === '' || $name === '' || $start <= 0 || ca_text_adult($name)) continue;
        $url = ca_site() . '/status.php';
        // Fehlertext der Störung (msg) gehört nie in den Chat – nur der öffentliche Name des Dienstes
        $out[] = ['ref' => 'status:' . $id . ':' . $start . ':down', 'ts' => $start, 'max_age' => 6 * 3600, 'msg' => ca_message('⚠️', $name . ' ist gestört', [], $url)];
        if ($end > 0) $out[] = ['ref' => 'status:' . $id . ':' . $start . ':up', 'ts' => $end, 'max_age' => 6 * 3600, 'msg' => ca_message('✅', $name . ' läuft wieder', [], $url)];
    }
    return $out;
}
function ca_collect(string $kind, ?callable $fetch = null): array {
    if (!isset(CA_KINDS[$kind])) return [];
    try {
        $l = match ($kind) { 'release' => ca_collect_release($fetch), 'event' => ca_collect_event($fetch), 'poster' => ca_collect_poster($fetch), 'status' => ca_collect_status($fetch) };
        usort($l, fn($a, $b) => $a['ts'] <=> $b['ts']);
        return $l;
    } catch (Throwable $e) {
        error_log('chatann: Quelle „' . $kind . '“ nicht lesbar – ' . $e->getMessage());
        return [];
    }
}

// ---------- Merker ----------
function ca_seen(string $kind): array { $j = json_decode(setting('chatann_seen_' . $kind, '[]'), true); return is_array($j) ? array_values(array_filter($j, 'is_string')) : []; }
function ca_seen_put(string $kind, array $refs): void { set_setting('chatann_seen_' . $kind, json_encode(array_slice(array_values(array_unique($refs)), -CA_SEEN_MAX))); }
/** Stand „gesehen“ setzen, nichts senden → true, wenn die Quelle gelesen werden konnte */
function ca_baseline(string $kind, ?callable $fetch = null): bool {
    $c = ca_collect($kind, $fetch);
    if (!$c && $kind !== 'status' && $kind !== 'poster' && $kind !== 'event') return false;   // Release-Quelle leer = GitHub weg → später noch einmal
    ca_seen_put($kind, array_merge(ca_seen($kind), array_column($c, 'ref')));
    set_setting('chatann_init_' . $kind, '1');
    return true;
}

// ---------- Ablage für den Server ----------
function ca_spool_pending(): int { return count(glob(ca_spool_dir() . '/*.json') ?: []); }
/** Auftrag ablegen (atomar) → true/false */
function ca_spool_put(string $room, string $kind, array $msg, ?int $now = null): bool {
    $dir = ca_spool_dir();
    if (!@is_dir($dir) || @is_link($dir) || !@is_writable($dir) || ca_spool_pending() >= CA_SPOOL_MAX) return false;
    static $seq = 0;   // Reihenfolge innerhalb derselben Sekunde bleibt erhalten (Dateiname sortiert, Server sendet in dieser Reihenfolge)
    $id = sprintf('%04x', ++$seq % 65536) . bin2hex(random_bytes(10));
    $doc = json_encode(['v' => 1, 'id' => $id, 'room' => $room, 'kind' => $kind, 'body' => $msg['body'], 'html' => $msg['html'], 'at' => $now ?? time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = $dir . '/.' . $id . '.part'; $final = $dir . '/' . gmdate('YmdHis') . '-' . $id . '.json';
    if ($doc === false || @file_put_contents($tmp, $doc, LOCK_EX) === false) return false;
    @chmod($tmp, 0640);
    if (!@rename($tmp, $final)) { @unlink($tmp); return false; }
    return true;
}

// ---------- Lauf (Aufgabe „chatann“ in cron.php) ----------
/** Neue Einträge seit dem letzten Lauf ablegen → Ergebnistext. $fetch: Test-Ersatz für GitHub. Wirft nie. */
function ca_run(?int $now = null, ?callable $fetch = null): string {
    $now = $now ?? time();
    try {
        $why = ca_paused_reason();
        if ($why !== '') return 'pausiert – ' . $why;
        $cfg = ca_cfg();
        $kinds = array_keys(array_filter($cfg['on']));
        if ($cfg['room'] === '' || !$kinds) return 'aus (kein Raum oder keine Art gewählt)';
        if (!ca_room_ok($cfg['room'], $now)) { ca_note('Zielraum nicht (mehr) erlaubt – nichts gesendet', 'warn'); return 'Zielraum nicht (mehr) erlaubt – nichts gesendet'; }
        $sent = 0; $skipped = 0;
        foreach ($kinds as $kind) {
            if (setting('chatann_init_' . $kind, '') !== '1') { ca_baseline($kind, $fetch); continue; }
            $seen = ca_seen($kind); $n = 0; $newSeen = $seen;
            foreach (ca_collect($kind, $fetch) as $c) {
                if (in_array($c['ref'], $seen, true)) continue;
                if ($c['max_age'] > 0 && $c['ts'] > 0 && $now - $c['ts'] > $c['max_age']) { $newSeen[] = $c['ref']; $skipped++; continue; }   // zu alt: nie nachträglich
                if ($n >= $cfg['max']) break;   // Rest im nächsten Lauf
                if (ca_text_adult($c['msg']['body']) || !ca_spool_put($cfg['room'], $kind, $c['msg'], $now)) {
                    if (ca_text_adult($c['msg']['body'])) { $newSeen[] = $c['ref']; continue; }
                    ca_note('Ablage nicht möglich (Ordner fehlt, voll oder nicht schreibbar) – später erneut', 'warn');
                    break;
                }
                $newSeen[] = $c['ref']; $n++; $sent++;
            }
            if ($newSeen !== $seen) ca_seen_put($kind, $newSeen);
        }
        $res = $sent . ' Mitteilung(en) abgelegt' . ($skipped ? ', ' . $skipped . ' zu alt übergangen' : '');
        if ($sent) ca_note($res, 'info');
        set_setting('chatann_last', gmdate('c', $now) . ' · ' . $res);
        return $res;
    } catch (Throwable $e) {
        error_log('chatann: Lauf fehlgeschlagen – ' . $e->getMessage());
        try { ca_note('Lauf fehlgeschlagen', 'warn'); } catch (Throwable $e2) { /* nie abstürzen */ }
        return 'Fehler (siehe Protokoll)';
    }
}
function ca_note(string $text, string $level): void { audit('GhostChat-Ankündigung: ' . $text, '', $level === 'warn' ? 'warn' : 'info', ['id' => null, 'username' => 'system']); }

// ---------- Einstellung + Test (Rechte prüft die Zentrale-Karte, inc/admin/ghostchat_tab.php) ----------
/** Einstellung speichern; $in: room, kind[art]=1, max → Meldung. Wirft InvalidArgumentException bei ungültigen Angaben. */
function ca_save(array $in, ?array $actor, ?callable $fetch = null): string {
    $room = is_string($in['room'] ?? null) ? trim($in['room']) : '';
    $want = []; foreach (array_keys(CA_KINDS) as $k) $want[$k] = is_array($in['kind'] ?? null) && ($in['kind'][$k] ?? '') === '1';
    $max = is_string($in['max'] ?? null) && preg_match('/^[1-5]$/', $in['max']) ? (int)$in['max'] : 2;
    if ($room !== '' && !ca_room_ok($room)) throw new InvalidArgumentException('Dieser Raum ist nicht wählbar (nur normale GhostChat-Räume, nie 🔞).');
    if ($room === '') $want = array_fill_keys(array_keys(CA_KINDS), false);
    $was = ca_cfg();
    foreach ($want as $k => $on) {
        if ($on && !$was['on'][$k]) { set_setting('chatann_init_' . $k, ''); ca_baseline($k, $fetch); }   // neu eingeschaltet: Stand = gesehen
        set_setting('chatann_on_' . $k, $on ? '1' : '');
    }
    set_setting('chatann_room', $room); set_setting('chatann_max', (string)$max);
    $on = array_keys(array_filter($want));
    audit('GhostChat-Ankündigungen gespeichert', ($room === '' ? 'aus' : $room) . ' · ' . ($on ? implode(',', $on) : '–') . ' · max ' . $max, 'security', $actor);
    return $room === '' ? 'Ankündigungen sind aus.' : 'Ankündigungen gespeichert.';
}
/** Testmitteilung (höchstens alle 20 s) → Meldung */
function ca_test(?array $actor, ?int $now = null): string {
    $now = $now ?? time();
    $why = ca_paused_reason();
    if ($why !== '') throw new InvalidArgumentException('Keine Testmitteilung: ' . $why);
    $room = ca_cfg()['room'];
    if ($room === '' || !ca_room_ok($room, $now)) throw new InvalidArgumentException('Zuerst einen erlaubten Raum wählen und speichern.');
    if ($now - (int)setting('chatann_test_at', '0') < 20) throw new InvalidArgumentException('Bitte kurz warten – Testmitteilungen höchstens alle 20 Sekunden.');
    $msg = ca_message('📣', 'Testmitteilung der GhostNode-Webseite', ['Ankündigungen sind eingerichtet.'], ca_site() . '/');
    if (!ca_spool_put($room, 'test', $msg, $now)) throw new InvalidArgumentException('Ablage nicht möglich (Ordner fehlt, voll oder nicht schreibbar).');
    set_setting('chatann_test_at', (string)$now);
    audit('GhostChat-Ankündigungen: Testmitteilung', $room, 'security', $actor);
    return 'Testmitteilung abgelegt – der Server sendet sie innerhalb einer Minute.';
}
