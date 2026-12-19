<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ⬆️ Update-Freigabe per Passkey (Besitzerin, 2026-12-08; Überarbeitung nach Sicherheits-Prüfung H1/H2) – eigene Umsetzung.
 *
 * Erster Weg bleibt unverändert: signierte Commits/Tags vom PC (update-signers). Zweiter Weg ohne PC:
 *   1. Anfrage   Besitzerin in der Zentrale (Passwort + 2FA) oder Claude („Server-Aktionen“, update_freigeben): Auftrag „update_commit <teil> <40-Hex>“
 *                (teil webseite | mastodon), nie während Not-Aus. Die Webseite legt nur den Auftrag ab (Tabelle admin_approvals + Auftragsdatei).
 *   2. Angebot   Der Root-Agent prüft den Commit in SEINEM git (fester Zweig, nur vorwärts) und legt ein Angebot als statische Datei auf die eigene
 *                Freigabe-Seite https://freigabe.<DOMAIN>/ (nginx, nur Dateien von root, kein PHP). Diese Seite zeigt Commit, installierten Stand
 *                und Betreffzeilen aus dem git des Servers.
 *   3. Passkey   Freigegeben wird dort mit dem eigenen Update-Passkey (rpId = freigabe.<DOMAIN>) – den kann die Hauptseite nie benutzen, weder
 *                die Anmeldung noch die Zentrale. Anmelde-Passkeys zählen nie, die Admin-App/Uhr auch nicht (fg_decide lehnt ab).
 *   4. Ablage    Die Antwort geht an freigabe-ablage.php (uf_ablage): die Webseite SPEICHERT NUR (Form, offene Anfrage, einmal) – sie prüft nichts
 *                Sicherheitsrelevantes; das macht der Root-Agent selbst (Block gn-update-agent: Herkunft genau https://freigabe.<DOMAIN>, Challenge,
 *                rpIdHash, UP + UV, Zähler, Signatur, Not-Aus/Sperre), danach Einmal-Pin + Update.
 * Grenze: Was die Besitzerin bestätigt, zeigt die Freigabe-Seite aus dem git des Servers – wer Schreibrecht auf dem Zweig bei GitHub hat, kann dort
 * Commits ablegen; die Seite zeigt deren Betreffzeilen, nicht den ganzen Code. Ein signiertes Tag vom PC bleibt der stärkere Weg.
 */
require_once __DIR__ . '/freigabe.php';
require_once __DIR__ . '/admindev.php';

const UF_ACTION = 'update_commit';
const UF_TEILE = ['webseite' => 'Webseite (mit Installer)', 'mastodon' => 'Mastodon (GhostNode-Fork)'];
if (!defined('UF_STATIC_DIR')) define('UF_STATIC_DIR', '/var/www/ghostnode-freigabe');   // statische Freigabe-Seite (nur root schreibt) – Tests lenken um
const UF_ABLAGE_MAX = 32768;

/** „<teil> <40 Hex>“ → [teil, sha] oder null */
function uf_arg(string $arg): ?array {
    return preg_match('/^(webseite|mastodon) ([0-9a-f]{40})$/', $arg, $m) ? [$m[1], $m[2]] : null;
}
function uf_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
/** ist $u die Besitzerin (nicht „Ansicht als Rolle“)? */
function uf_is_owner(?array $u): bool {
    $own = adm_owner_id();
    return $u && empty($u['preview']) && (($own > 0 && (int)($u['id'] ?? 0) === $own) || (function_exists('roles_root_session') && roles_root_session($u)));   // 👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin
}
function uf_status(): ?array {
    if (function_exists('sv_status')) return sv_status();
    $f = SV_DIR . '/status.json';
    $j = @is_readable($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($j) ? $j : null;
}

/** Stand vom Root-Agent (status.json → update_info), geprüft */
function uf_info(): array {
    $u = uf_status()['update_info'] ?? [];
    $u = is_array($u) ? $u : [];
    $pk = is_array($u['passkeys'] ?? null) ? $u['passkeys'] : [];
    $fps = array_values(array_filter(array_map('strval', (array)($pk['fps'] ?? [])), fn($x) => (bool)preg_match('/^[0-9a-f]{64}$/', $x)));
    $state = in_array($pk['state'] ?? '', ['an', 'aus', 'fehler'], true) ? (string)$pk['state'] : 'aus';
    if ($state === 'an' && !$fps) $state = 'aus';
    $host = strtolower((string)($u['host'] ?? ''));
    if (!preg_match('/^freigabe\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) $host = '';
    $teile = [];
    foreach (UF_TEILE as $t => $_) {
        $v = $u['teile'][$t] ?? null;
        if (!is_array($v)) continue;
        $c = [];
        foreach (array_slice((array)($v['commits'] ?? []), 0, 20) as $x)
            if (is_array($x) && preg_match('/^[0-9a-f]{40}$/', (string)($x['sha'] ?? '')))
                $c[] = ['sha' => (string)$x['sha'], 'subject' => mb_substr((string)($x['subject'] ?? ''), 0, 160), 'date' => mb_substr((string)($x['date'] ?? ''), 0, 25),
                    'author' => mb_substr((string)($x['author'] ?? ''), 0, 200), 'merge' => !empty($x['merge']), 'signiert' => !empty($x['signiert']), 'bereinigt' => !empty($x['bereinigt'])];
        $h = fn($k) => preg_match('/^[0-9a-f]{40}$/', (string)($v[$k] ?? '')) ? (string)$v[$k] : '';
        $teile[$t] = ['installed' => $h('installed'), 'remote' => $h('remote'), 'commits' => $c, 'ahead' => max(0, (int)($v['ahead'] ?? 0)),
            'root_paths' => array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 200), array_filter((array)($v['root_paths'] ?? []), 'is_string')), 0, 30), 'root_more' => max(0, (int)($v['root_more'] ?? 0)),
            'branch' => preg_match('/^[A-Za-z0-9._\/-]{1,60}$/', (string)($v['branch'] ?? '')) ? (string)$v['branch'] : '', 'error' => mb_substr((string)($v['error'] ?? ''), 0, 160)];
    }
    return ['state' => $state, 'fps' => $fps, 'error' => mb_substr((string)($pk['error'] ?? ''), 0, 200), 'host' => $host, 'seite' => !empty($u['seite']),
        'sperre' => !empty($u['sperre']), 'teile' => $teile, 'checked' => (int)($u['checked'] ?? 0)];
}
/** Link zur Freigabe-Seite für eine Anfrage – nur, wenn der Agent das Angebot schon abgelegt hat */
function uf_link(array $row): string {
    $host = uf_info()['host'];
    return $host !== '' && preg_match('/^[0-9a-f]{16}$/', (string)$row['rid']) && @is_file(UF_STATIC_DIR . '/a/' . $row['rid'] . '.json') ? 'https://' . $host . '/#a=' . $row['rid'] : '';
}

/**
 * Anfrage anlegen und den Auftrag für den Agent ablegen → Zeile aus admin_approvals. $claude: aus dem Claude-Konnektor (FG_SELF_CLAUDE, $extra = ['id',
 * 'client']); sonst Zentrale (Passwort + 2FA der letzten 5 Minuten). Commit muss zu den neuen Commits gehören, die der Agent für diesen Teil meldet.
 */
function uf_request(?array $me, string $teil, string $sha, bool $claude = false, array $extra = []): array {
    $sha = strtolower(trim($sha));
    if (!uf_is_owner($me)) throw new InvalidArgumentException('Update-Freigaben fragt nur die Besitzerin an.');
    if (uf_panic()) throw new InvalidArgumentException('Not-Aus ist an – Update-Freigaben sind gesperrt.');
    if (!isset(UF_TEILE[$teil])) throw new InvalidArgumentException('Unbekannter Teil.');
    if (!preg_match('/^[0-9a-f]{40}$/', $sha)) throw new InvalidArgumentException('Bitte den vollständigen Commit (40 Hex-Zeichen) angeben – nie einen gekürzten.');
    if (!function_exists('sv_is_superuser') || !sv_is_superuser($me)) throw new InvalidArgumentException('Server-Aufträge gibt nur ein RootAdmin – auf dem Server als root: ghostnode rootadmin @' . (string)($me['username'] ?? ''));
    $inf = uf_info();
    if ($inf['state'] !== 'an') throw new InvalidArgumentException('Auf dem Server ist noch kein Update-Passkey eingetragen (einmalig als root: ghostnode freigabe passkey neu).');
    if ($inf['sperre']) throw new InvalidArgumentException('Die Update-Sperre ist an (Not-Aus wurde gesehen) – aufheben nur als root: ghostnode freigabe sperre aus.');
    if (!$inf['seite']) throw new InvalidArgumentException('Die Freigabe-Seite ' . ($inf['host'] ?: 'freigabe.<domain>') . ' ist noch nicht eingerichtet (DNS-Eintrag, dann ghostnode update).');
    $t = $inf['teile'][$teil] ?? null;
    if (!$t) throw new InvalidArgumentException('Der Server meldet für diesen Teil noch keinen Stand (' . UF_TEILE[$teil] . ').');
    if (!in_array($sha, array_column($t['commits'], 'sha'), true)) throw new InvalidArgumentException('Dieser Commit ist kein neuer Stand auf dem Zweig (nur Commits aus der Liste – nie zurück oder seitwärts).');
    if (!$claude && !sv_stepup_ok($me)) throw new InvalidArgumentException(twofa_admin_reason($me));
    $row = fg_create($me, UF_ACTION, $teil . ' ' . $sha, !$claude, $extra, $claude);
    if (!empty($row['existing'])) return $row;
    try { sv_job_write((string)$row['job_id'], UF_ACTION, (string)$row['arg'], (string)$row['requester'], '', ['rid' => (string)$row['rid']] + ($claude ? ['via' => 'claude'] : [])); }
    catch (InvalidArgumentException $e) {
        site_db()->prepare("UPDATE admin_approvals SET status = 'abgelaufen', agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute([mb_substr($e->getMessage(), 0, 200), (int)$row['id']]);
        throw $e;
    }
    return $row;
}

/** offene Update-Anfragen (älteste zuerst) */
function uf_open(): array {
    fg_schema(); fg_expire();
    $st = site_db()->prepare("SELECT * FROM admin_approvals WHERE status = 'offen' AND action = ? AND expires >= ? ORDER BY id ASC LIMIT 20"); $st->execute([UF_ACTION, fg_now()]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** letzte Update-Anfragen */
function uf_recent(int $n = 6): array {
    fg_schema();
    $st = site_db()->prepare('SELECT * FROM admin_approvals WHERE action = ? ORDER BY id DESC LIMIT ' . max(1, min(20, $n))); $st->execute([UF_ACTION]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Ergebnis des Agents übernehmen: läuft (Angebot/Update) → Hinweis; ok/Fehler → freigegeben; abgelehnt → abgelehnt. → Anzahl geänderter Zeilen */
function uf_sync(): int {
    fg_schema();
    $db = site_db(); $n = 0;
    $st = $db->prepare("SELECT * FROM admin_approvals WHERE action = ? AND agent_state NOT IN ('angenommen', 'abgelehnt', 'Fehler') AND created >= ?"); $st->execute([UF_ACTION, fg_now() - 86400]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = SV_DIR . '/results/' . $r['job_id'] . '.json';
        $j = @is_readable($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (!is_array($j)) continue;
        $s = (string)($j['state'] ?? '');
        $note = mb_substr(trim((string)($s === 'läuft' ? ($j['approval'] ?? $j['out'] ?? '') : ($s === 'ok' ? ($j['approval'] ?? '') : ($j['out'] ?? '')))), 0, 200);
        if ($s === 'läuft') {
            $agent = !empty($j['approval']) ? 'läuft' : 'angeboten';
            if ($r['agent_state'] === $agent && $r['agent_note'] === $note) continue;
            $db->prepare('UPDATE admin_approvals SET agent_state = ?, agent_note = ? WHERE id = ?')->execute([$agent, $note, (int)$r['id']]);
            if ($agent === 'läuft' && $r['status'] === 'offen') $db->prepare("UPDATE admin_approvals SET status = 'freigegeben', decided = ? WHERE id = ?")->execute([fg_now(), (int)$r['id']]);
        } elseif (in_array($s, ['ok', 'Fehler', 'abgelehnt'], true)) {
            $db->prepare('UPDATE admin_approvals SET status = ?, decided = ?, agent_state = ?, agent_note = ? WHERE id = ?')
               ->execute([$s === 'abgelehnt' ? 'abgelehnt' : 'freigegeben', fg_now(), $s === 'ok' ? 'angenommen' : $s, $note, (int)$r['id']]);
            fg_log($s === 'ok' ? 'Server hat das Update mit Passkey-Freigabe installiert' : ($s === 'abgelehnt' ? 'Server hat abgelehnt' : 'Update mit Fehler beendet'), $r, null, $note, $s === 'ok' ? 'ok' : 'abgelehnt');
        } else continue;
        $n++;
    }
    return $n;
}

/**
 * Ablage-Endpunkt (freigabe-ablage.php) für die statische Freigabe-Seite: speichert eine Passkey-Antwort NUR ab – geprüft wird sie vom Root-Agent.
 *   {"t":"a","rid":…,"id","cdj","ad","sig"}   Antwort auf ein Angebot (offene Update-Anfrage, Angebot liegt auf der Seite)
 *   {"t":"r","reg":…,"id","cdj","att"}        Antwort auf eine Registrierung (liegt auf der Seite)
 * Nur von der Herkunft https://freigabe.<DOMAIN> (CORS), jede Antwort höchstens einmal. → [HTTP-Code, Kopfzeilen, JSON]
 */
function uf_ablage(string $method, string $origin, string $body): array {
    $host = uf_info()['host'];
    $allow = $host !== '' ? 'https://' . $host : '';
    $hdr = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'Vary' => 'Origin'];
    if ($allow !== '' && $origin === $allow) $hdr += ['Access-Control-Allow-Origin' => $allow, 'Access-Control-Allow-Methods' => 'POST', 'Access-Control-Allow-Headers' => 'Content-Type', 'Access-Control-Max-Age' => '600'];
    if ($method === 'OPTIONS') return [$allow !== '' && $origin === $allow ? 204 : 403, $hdr, []];
    if ($method !== 'POST') return [405, $hdr, ['error' => 'Nur POST.']];
    if ($allow === '' || $origin !== $allow) return [403, $hdr, ['error' => 'Nur von der Freigabe-Seite.']];
    if (strlen($body) > UF_ABLAGE_MAX) return [413, $hdr, ['error' => 'Zu groß.']];
    $in = json_decode($body, true, 4);
    if (!is_array($in)) return [400, $hdr, ['error' => 'Ungültige Daten.']];
    $b = fn($k, $max) => is_string($in[$k] ?? null) && strlen($in[$k]) >= 2 && strlen($in[$k]) <= $max && preg_match('/^[A-Za-z0-9_-]+$/', $in[$k]) ? $in[$k] : null;
    $dir = SV_DIR . '/upd-antworten';
    if (!@is_dir($dir) || !@is_writable($dir)) return [503, $hdr, ['error' => 'Ablage auf dem Server fehlt (ghostnode update).']];
    if (($in['t'] ?? '') === 'a') {
        $rid = (string)($in['rid'] ?? '');
        $r = preg_match('/^[0-9a-f]{16}$/', $rid) ? fg_row($rid) : null;
        if (!$r || $r['action'] !== UF_ACTION || $r['status'] !== 'offen' || (int)$r['expires'] < fg_now() || !@is_file(UF_STATIC_DIR . '/a/' . $rid . '.json')) return [404, $hdr, ['error' => 'Kein offenes Angebot (abgelaufen oder schon beantwortet).']];
        $d = ['id' => $b('id', 1400), 'cdj' => $b('cdj', 11000), 'ad' => $b('ad', 2000), 'sig' => $b('sig', 1400)];
        $file = $dir . '/a-' . $rid . '.json';
    } elseif (($in['t'] ?? '') === 'r') {
        $reg = (string)($in['reg'] ?? '');
        if (!preg_match('/^[0-9a-f]{16}$/', $reg) || !@is_file(UF_STATIC_DIR . '/r/' . $reg . '.json')) return [404, $hdr, ['error' => 'Keine offene Registrierung.']];
        $d = ['id' => $b('id', 1400), 'cdj' => $b('cdj', 11000), 'att' => $b('att', 24000)];
        $file = $dir . '/r-' . $reg . '.json'; $r = null;
    } else return [400, $hdr, ['error' => 'Ungültige Daten.']];
    if (in_array(null, $d, true)) return [400, $hdr, ['error' => 'Antwort unvollständig.']];
    $fh = @fopen($file, 'x');   // einmal: eine zweite Antwort überschreibt nie die erste
    if (!$fh) return [409, $hdr, ['error' => 'Antwort liegt schon vor.']];
    fwrite($fh, json_encode($d, JSON_UNESCAPED_SLASHES)); fclose($fh); @chmod($file, 0640);
    if ($r) fg_log('Passkey-Antwort von der Freigabe-Seite abgelegt (Prüfung im Root-Agent)', $r, null);
    return [200, $hdr, ['ok' => true]];
}
