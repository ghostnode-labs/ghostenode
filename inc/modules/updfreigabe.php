<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ⬆️ Update-Freigabe per Passkey (Besitzerin, 2026-12-08) – eigene Umsetzung.
 *
 * Bisher installiert der Server nur Commits/Tags, die die Besitzerin auf ihrem PC mit ihrem SSH-Schlüssel signiert (update-signers). Dieser
 * Weg bleibt unverändert. Zweiter Weg: in der Admin-Zentrale (🖥 Server → „⬆️ Update freigeben“) einen bestimmten Commit anfragen und ihn
 * NUR mit dem Passkey der Besitzerin (WebAuthn, Nutzerprüfung Pflicht) freigeben:
 *
 *   Auftrag   update_commit, Argument „<teil> <40-Hex-Commit>“ (teil: webseite | mastodon) – nie ein kurzer Commit
 *   Anfrage   die Besitzerin in der Zentrale (Passwort + 2FA wie bei kritischen Aufträgen) oder der Claude-Konnektor „Server-Aktionen“
 *             (FG_SELF_CLAUDE) – beides legt nur eine Anfrage an (Tabelle admin_approvals, 10 Minuten), nie während Not-Aus
 *   Freigabe  NUR die Besitzerin, NUR mit einem Passkey, den root für Update-Freigaben eingetragen hat („ghostnode freigabe passkey add
 *             <fingerabdruck>“) – nie mit der Admin-App/Uhr (fg_decide lehnt ab), nie mit Passwort/TOTP allein, nie über Claude
 *   Challenge SHA-256 von „gn-update-v1\n<Anfrage>\n<Auftrags-ID>\n<teil>\n<sha>\n<gültig bis>“ – die Bestätigung gilt genau für diesen Auftrag
 *   Prüfung   die Webseite prüft vorab (Fehler sofort sichtbar, Zähler der Webseite bleibt stimmig); VERBINDLICH prüft der Root-Agent selbst
 *             (Block gn-update-agent: Signatur, origin, rpId, UP+UV, Zähler, einmalig) – einer übernommenen Webseite wird nicht geglaubt
 *   Update    der Agent schreibt danach einen Einmal-Pin und startet das Update; gn_git_update installiert den Commit nur, wenn er auf dem
 *             Zweig liegt und ein Nachfolger des installierten Stands ist
 *
 * Gelesen (nur zur Orientierung): W3C Web Authentication Level 2 – §5.5 PublicKeyCredentialRequestOptions (challenge, rpId, allowCredentials,
 * userVerification), §7.2 Verifying an Authentication Assertion. Die Prüfbausteine stammen aus inc/core/webauthn.php (eigene Umsetzung).
 */
require_once __DIR__ . '/freigabe.php';
require_once __DIR__ . '/admindev.php';
require_once __DIR__ . '/../core/webauthn.php';

const UF_ACTION = 'update_commit';
const UF_SIG_PREFIX = 'gn-update-v1';
const UF_TEILE = ['webseite' => 'Webseite (mit Installer)', 'mastodon' => 'Mastodon (GhostNode-Fork)'];
const UF_TIMEOUT_MS = 120000;

/** „<teil> <40 Hex>“ → [teil, sha] oder null */
function uf_arg(string $arg): ?array {
    return preg_match('/^(webseite|mastodon) ([0-9a-f]{40})$/', $arg, $m) ? [$m[1], $m[2]] : null;
}
/** Text, dessen SHA-256 die Challenge ist (gleich im Root-Agent: upd_text) */
function uf_canonical(string $rid, string $jobId, string $teil, string $sha, int $expires): string {
    return UF_SIG_PREFIX . "\n" . $rid . "\n" . $jobId . "\n" . $teil . "\n" . $sha . "\n" . $expires;
}
function uf_challenge(array $row): string {
    $p = uf_arg((string)$row['arg']);
    if (!$p) throw new InvalidArgumentException('Ungültige Anfrage.');
    return hash('sha256', uf_canonical((string)$row['rid'], (string)$row['job_id'], $p[0], $p[1], (int)$row['expires']), true);
}
/** Fingerabdruck eines öffentlichen Schlüssels (PEM) = SHA-256 des SPKI (DER) als Hex – gleich im Root-Script/Agent */
function uf_fp(string $pem): string {
    $der = base64_decode((string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);
    return $der === false || $der === '' ? '' : hash('sha256', $der);
}
/** eingestellte rpId ohne Anfrage (für das Terminal): GN_WEBAUTHN_RP_ID → Einstellung „webauthn_rp_id“ → Host von „site_url“ ohne www. */
function uf_rp_id_config(): string {
    $cfg = strtolower(trim((string)(getenv('GN_WEBAUTHN_RP_ID') ?: setting('webauthn_rp_id', ''))));
    if ($cfg === '') $cfg = (string)preg_replace('/^www\./', '', strtolower((string)parse_url((string)setting('site_url', ''), PHP_URL_HOST)));
    return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $cfg) ? $cfg : '';
}
function uf_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
/** ist $u die Besitzerin (nicht „Ansicht als Rolle“)? */
function uf_is_owner(?array $u): bool {
    $own = adm_owner_id();
    return $u && $own > 0 && (int)($u['id'] ?? 0) === $own && empty($u['preview']);
}

/** Stand vom Root-Agent (status.json → update_info), geprüft: eingetragene Passkeys + je Teil installierter/neuester Commit + Liste */
function uf_info(): array {
    $s = function_exists('sv_status') ? sv_status() : null;
    $u = is_array($s['update_info'] ?? null) ? $s['update_info'] : [];
    $pk = is_array($u['passkeys'] ?? null) ? $u['passkeys'] : [];
    $keys = [];
    foreach ((array)($pk['keys'] ?? []) as $k) {
        if (!is_array($k) || !preg_match('/^[0-9a-f]{64}$/', (string)($k['fp'] ?? '')) || !preg_match('/^[A-Za-z0-9_-]{2,1400}$/', (string)($k['cred'] ?? ''))) continue;
        $keys[] = ['fp' => (string)$k['fp'], 'cred' => (string)$k['cred'], 'rp' => strtolower((string)($k['rp'] ?? '')), 'alg' => (int)($k['alg'] ?? 0)];
    }
    $state = in_array($pk['state'] ?? '', ['an', 'aus', 'fehler'], true) ? (string)$pk['state'] : 'aus';
    if ($state === 'an' && !$keys) $state = 'aus';
    $teile = [];
    foreach (UF_TEILE as $t => $_) {
        $v = $u['teile'][$t] ?? null;
        if (!is_array($v)) continue;
        $c = [];
        foreach (array_slice((array)($v['commits'] ?? []), 0, 20) as $x)
            if (is_array($x) && preg_match('/^[0-9a-f]{40}$/', (string)($x['sha'] ?? '')))
                $c[] = ['sha' => (string)$x['sha'], 'subject' => mb_substr((string)($x['subject'] ?? ''), 0, 160), 'date' => mb_substr((string)($x['date'] ?? ''), 0, 25)];
        $h = fn($k) => preg_match('/^[0-9a-f]{40}$/', (string)($v[$k] ?? '')) ? (string)$v[$k] : '';
        $teile[$t] = ['installed' => $h('installed'), 'remote' => $h('remote'), 'commits' => $c, 'ahead' => max(0, (int)($v['ahead'] ?? 0)),
            'branch' => preg_match('/^[A-Za-z0-9._\/-]{1,60}$/', (string)($v['branch'] ?? '')) ? (string)$v['branch'] : '', 'error' => mb_substr((string)($v['error'] ?? ''), 0, 160)];
    }
    return ['state' => $state, 'keys' => $keys, 'error' => mb_substr((string)($pk['error'] ?? ''), 0, 200), 'teile' => $teile, 'checked' => (int)($u['checked'] ?? 0)];
}

/**
 * Anfrage anlegen → Zeile aus admin_approvals. $claude: aus dem Claude-Konnektor (FG_SELF_CLAUDE, $extra = ['id', 'client']); sonst Zentrale
 * (Passwort + 2FA der letzten 5 Minuten nötig). Commit muss zu den neuen Commits gehören, die der Agent für diesen Teil meldet.
 */
function uf_request(?array $me, string $teil, string $sha, bool $claude = false, array $extra = []): array {
    $sha = strtolower(trim($sha));
    if (!uf_is_owner($me)) throw new InvalidArgumentException('Update-Freigaben fragt nur die Besitzerin an.');
    if (uf_panic()) throw new InvalidArgumentException('Not-Aus ist an – Update-Freigaben sind gesperrt.');
    if (!isset(UF_TEILE[$teil])) throw new InvalidArgumentException('Unbekannter Teil.');
    if (!preg_match('/^[0-9a-f]{40}$/', $sha)) throw new InvalidArgumentException('Bitte den vollständigen Commit (40 Hex-Zeichen) angeben – nie einen gekürzten.');
    if (!function_exists('sv_is_superuser') || !sv_is_superuser($me)) throw new InvalidArgumentException('Server-Aufträge gibt nur ein Superuser – auf dem Server als root: ghostnode superuser @' . (string)($me['username'] ?? ''));
    $inf = uf_info();
    if ($inf['state'] !== 'an') throw new InvalidArgumentException('Auf dem Server ist noch kein Passkey für Update-Freigaben eingetragen (einmalig als root: ghostnode freigabe passkey add <fingerabdruck>).');
    $t = $inf['teile'][$teil] ?? null;
    if (!$t) throw new InvalidArgumentException('Der Server meldet für diesen Teil noch keinen Stand (' . UF_TEILE[$teil] . ').');
    if (!in_array($sha, array_column($t['commits'], 'sha'), true)) throw new InvalidArgumentException('Dieser Commit ist kein neuer Stand auf dem Zweig (nur Commits aus der Liste – nie zurück oder seitwärts).');
    if (!$claude && !sv_stepup_ok($me)) throw new InvalidArgumentException('Bitte zuerst oben mit Passwort und 2FA bestätigen (gilt 5 Minuten).');
    return fg_create($me, UF_ACTION, $teil . ' ' . $sha, !$claude, $extra, $claude);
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

/** gemeinsame Prüfungen vor Optionen/Abschluss → [Anfrage, Passkeys der Besitzerin (mit Zeile aus webauthn_credentials), rpId] */
function uf_ready(?array $me, string $rid): array {
    if (!uf_is_owner($me)) throw new PkError('Update-Freigaben gibt nur die Besitzerin mit ihrem Passkey.');
    if (uf_panic()) throw new PkError('Not-Aus ist an – Update-Freigaben sind gesperrt.');
    fg_expire();
    $r = fg_row($rid);
    if (!$r || (string)$r['action'] !== UF_ACTION || !uf_arg((string)$r['arg'])) throw new PkError('Anfrage nicht gefunden.');
    if ($r['status'] !== 'offen') throw new PkError('Diese Anfrage ist schon ' . (FG_STATES[$r['status']] ?? $r['status']) . '.');
    if ((int)$r['expires'] < fg_now()) throw new PkError('Diese Anfrage ist abgelaufen.');
    if ((int)$r['requester_id'] !== (int)$me['id']) throw new PkError('Nur eigene Anfragen der Besitzerin.');
    $inf = uf_info();
    if ($inf['state'] !== 'an') throw new PkError('Auf dem Server ist kein Passkey für Update-Freigaben eingetragen (ghostnode freigabe passkey add).');
    $rp = webauthn_rp();
    $own = [];
    foreach ($inf['keys'] as $k) {
        if ($k['rp'] !== $rp['id']) continue;
        $raw = pk_b64u_dec($k['cred']);
        $row = $raw !== null && $raw !== '' ? webauthn_find($raw) : null;
        if ($row && (int)$row['user_id'] === (int)$me['id'] && uf_fp((string)$row['public_key']) === $k['fp'] && empty($row['flagged'])) $own[] = $k + ['row' => $row, 'raw' => $raw];
    }
    if (!$own) throw new PkError('Keiner deiner Passkeys ist auf dem Server für Update-Freigaben eingetragen (für ' . $rp['id'] . ').');
    return [$r, $own, $rp];
}

/** Optionen für navigator.credentials.get (Challenge = SHA-256 des festen Textes, nur die eingetragenen Passkeys, Nutzerprüfung Pflicht) */
function uf_options(?array $me, string $rid): array {
    [$r, $own, $rp] = uf_ready($me, $rid);
    return ['challenge' => pk_b64u(uf_challenge($r)), 'rpId' => $rp['id'], 'timeout' => UF_TIMEOUT_MS, 'userVerification' => 'required',
        'allowCredentials' => array_map(fn($k) => ['type' => 'public-key', 'id' => $k['cred']], $own)];
}

/**
 * Antwort des Passkeys prüfen (Vorprüfung der Webseite) und den Auftrag mit der vollständigen Bestätigung für den Root-Agent ablegen. → Meldung
 */
function uf_finish(?array $me, string $rid, array $cred): array {
    [$r, $own, $rp] = uf_ready($me, $rid);
    $raw = pk_b64u_dec($cred['id'] ?? null);
    $k = null;
    foreach ($own as $x) if ($raw !== null && hash_equals($x['raw'], $raw)) $k = $x;
    if (!$k) throw new PkError('Dieser Passkey ist nicht für Update-Freigaben eingetragen.');
    $row = $k['row'];
    try { $v = pk_login_verify($rp, uf_challenge($r), $cred, ['cred_raw' => $raw] + $row, true); }
    catch (PkError $e) { fg_log('Passkey-Bestätigung abgelehnt', $r, $me, $e->getMessage(), 'abgelehnt'); throw $e; }
    if ($v['clone']) {
        site_db()->prepare('UPDATE webauthn_credentials SET flagged = 1 WHERE id = ?')->execute([(int)$row['id']]);
        fg_log('Passkey mit auffälligem Zähler – abgelehnt', $r, $me, (string)$row['name'], 'abgelehnt');
        throw new PkError('Der Passkey hat einen auffälligen Zähler (möglicherweise kopiert) – abgelehnt.');
    }
    site_db()->prepare('UPDATE webauthn_credentials SET sign_count = ?, last_used = ? WHERE id = ?')->execute([$v['signCount'], date('Y-m-d H:i:s'), (int)$row['id']]);
    $db = site_db(); $now = fg_now();
    $up = $db->prepare("UPDATE admin_approvals SET status = 'freigegeben', decided = ?, decided_by = ?, device_id = 0, key_fp = ? WHERE id = ? AND status = 'offen'");
    $up->execute([$now, mb_substr((string)$me['username'] . ' (Passkey ' . mb_substr((string)$row['name'], 0, 40) . ')', 0, 120), $k['fp'], (int)$r['id']]);
    if ($up->rowCount() !== 1) throw new PkError('Diese Anfrage wurde gerade schon entschieden.');
    $appr = ['kind' => 'passkey', 'rid' => (string)$r['rid'], 'fp' => $k['fp'], 'exp' => (int)$r['expires'], 'id' => pk_b64u($raw),
        'cdj' => (string)$cred['clientDataJSON'], 'ad' => (string)$cred['authenticatorData'], 'sig' => (string)$cred['signature']];
    try {
        sv_job_write((string)$r['job_id'], UF_ACTION, (string)$r['arg'], (string)$r['requester'], '', (int)$r['self_req'] === FG_SELF_CLAUDE ? ['via' => 'claude'] : [], $appr);
    } catch (InvalidArgumentException $e) {
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute([mb_substr($e->getMessage(), 0, 200), (int)$r['id']]);
        fg_log('Auftrag konnte nicht abgelegt werden', $r, $me, $e->getMessage(), 'fehler');
        throw new PkError($e->getMessage());
    }
    $db->prepare("UPDATE admin_approvals SET extra = '' WHERE id = ?")->execute([(int)$r['id']]);
    fg_log('mit Passkey freigegeben', $r, $me, 'Passkey ' . mb_substr((string)$row['name'], 0, 40) . ' · Schlüssel ' . substr($k['fp'], 0, 16) . '… · Auftrag an den Server übergeben');
    return ['ok' => true, 'status' => 'freigegeben', 'msg' => '✅ Mit Passkey freigegeben – der Server prüft die Bestätigung selbst und installiert den Commit innerhalb einer Minute.'];
}
