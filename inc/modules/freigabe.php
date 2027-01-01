<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Freigabe-Anfragen (Besitzerin, 2026-12-05) – eigene Umsetzung.
 *
 * Ein normaler Admin (Recht system.manage, kein RootAdmin) tippt in der Zentrale statt des Server-Codes „🔐 Freigabe anfragen“.
 * Ein RootAdmin bestätigt auf seinem gekoppelten Handy oder seiner Uhr (Admin-App, Freigabe „approve“). Das Gerät signiert dabei mit
 * seinem Schlüssel aus dem Android Keystore (ECDSA P-256, SHA-256) einen festen Text:
 *
 *     gn-approve-v1\n<Anfrage-ID>\n<Auftrags-ID>\n<Auftrag>\n<Argument>\n<Antragsteller>\n<gültig bis>
 *
 * Die Webseite legt danach den Auftrag mit dieser Freigabe ab (Schlüssel-Fingerabdruck, Signatur, gültig bis). Entscheidend ist der
 * ROOT-AGENT: er prüft die Signatur selbst gegen eine Liste öffentlicher Schlüssel, die nur root pflegt (/etc/ghostnode/approvers,
 * „ghostnode freigabe geraet add <fingerabdruck>“) – die Webseite kann dort nie einen Schlüssel eintragen. Jede Freigabe gilt einmal.
 *
 * Erweiterung (Lead, 2026-12-05): sobald auf dem Server mindestens ein Freigabe-Gerät eingetragen ist, brauchen auch die
 * RootAdmin-Aufträge (SV_SUPERUSER_ONLY: Zugänge, RootAdmin, Ports öffnen, DNS ändern) von RootAdmins eine Geräte-Freigabe – der
 * RootAdmin bestätigt die eigene Anfrage auf seinem Gerät. Damit kann eine übernommene Webseite keine kritischen Aufträge mehr
 * „als RootAdmin“ abgeben. Normale Aufträge (Neustarts, Backups …) bleiben für RootAdmin frei. Panik/18+ sind nicht betroffen.
 *
 * 🔞 Besitzerin, 2026-12-05: manuelle „Verified 18+“-Freigabe (Auftrag FG_AGE_ACTION = „age_grant“, Argument „<vrc_id> <Tage> <Notiz-Hash>“).
 * Nur die Besitzerin stellt die Anfrage (Zentrale, Passwort + 2FA) und nur sie entscheidet sie auf IHREM Gerät. Anders als Server-Aufträge
 * geht sie nicht an den Root-Agent: die Webseite prüft die Signatur selbst (wie unten) und dass der Fingerabdruck in der vom Root-Agent
 * gemeldeten Liste steht (fg_approvers), und trägt die Freigabe erst dann ein (nx_age_grant_apply). Die Notiz liegt bis zur Entscheidung
 * in „extra“ und ist über ihren Hash im signierten Text gebunden.
 *
 * 🔌 Claude-Konnektor „Server-Aktionen“ (Besitzerin, 2026-12-07; inc/modules/mcpconn_aktionen.php): ändernde Aktionen, die Claude für die
 * Besitzerin anfragt, sind Freigabe-Anfragen mit self_req = FG_SELF_CLAUDE. Sie entscheidet NUR die Besitzerin auf IHREM Gerät (wie age_grant),
 * nie während Not-Aus, und während der Wartung nur „Wartung aus“. Server-Aufträge gehen mit „via: claude“ an den Agent, der dafür IMMER die
 * Geräte-Signatur prüft (gn-claude-agent). „Wartung an/aus“ (FG_MAINT_ACTION) setzt die Webseite selbst nach der Signaturprüfung hier.
 *
 * ⬆️ Update-Freigabe per Passkey (Besitzerin, 2026-12-08; inc/modules/updfreigabe.php): Anfragen „update_commit“ liegen in derselben Tabelle,
 * werden aber NIE auf einem Gerät entschieden (fg_decide lehnt ab, fg_open zeigt sie der App nicht) – nur mit dem Passkey der Besitzerin in der Zentrale.
 *
 * Fingerabdruck eines Geräts = SHA-256 des öffentlichen Schlüssels (SPKI, DER) als Hex – gleich in Webseite (adm_key_fp), App und
 * Root-Script; angezeigt in Vierergruppen.
 */

const FG_SCHEMA = '1';
const FG_TTL = 600;                 // eine Anfrage gilt 10 Minuten
const FG_SIG_PREFIX = 'gn-approve-v1';
const FG_MAX_OPEN = 5;              // offene Anfragen je Person
const FG_AGE_ACTION = 'age_grant';  // 🔞 manuelle 18+-Freigabe der Besitzerin (nie ein Auftrag für den Agent)
/**
 * 🔞 Darkroom-Sperre „hart“ → „weich“ (Leitung 2026-12-13): der Schutz sinkt – darum wie age_grant nur die Besitzerin (Zentrale, Passwort + 2FA)
 * UND ihre Geräte-Freigabe; Argument fest „weich“. Die Webseite prüft die Signatur selbst und schaltet erst dann (fg_dr_apply). „weich“ → „hart“
 * (Schutz steigt) geht sofort ohne Gerät und bricht offene Anfragen ab. Nie ein Auftrag für den Agent.
 */
const FG_DR_ACTION = 'darkroom_weich';
/**
 * 🔞 *** an bzw. Vorschau in Discord erlauben (Review 2026-12-13): der Schutz sinkt (Darkroom-Beiträge mit Freigabe erscheinen auf der NSFW-Seite/
 * im Bot) – wie FG_DR_ACTION nur die Besitzerin (Zentrale, Passwort + 2FA) UND, sobald ein Freigabe-Gerät eingetragen ist, ihre Geräte-Freigabe.
 * Argument fest „strip“ oder „vorschau“. Die Webseite schaltet erst nach der Signaturprüfung (fg_strip_apply). Ausschalten geht sofort.
 */
const FG_STRIP_ACTION = 'strip_an';
/**
 * 🔞 GhostStrip Chat: 18+-Räume nach einem Not-Aus wieder freigeben (Leitung 2026-12-13, Schutz sinkt) – wie darkroom_weich nur die Besitzerin
 * (Zentrale, Passwort + 2FA) UND ihre Geräte-Freigabe, sobald ein Gerät eingetragen ist. Argument „frei <Freigabe-Nummer>“ (gilt nur für die
 * Sperre, für die es angefragt wurde). Die Webseite prüft die Signatur selbst und hebt die Sperre erst dann auf (fg_ch18_apply). Nie ein Auftrag für den Agent.
 */
const FG_CH18_ACTION = 'chat18_frei';
/**
 * 🔞 18++ vergeben (Besitzerin 2026-12-18, inc/modules/adultpp.php): wie age_grant nur die Besitzerin (Zentrale, Passwort + 2FA) UND ihre
 * Geräte-Freigabe, sobald ein Gerät eingetragen ist. Argument „u<Konto> <Tage> <Notiz-Hash>“ (pp_fg_arg). Die Webseite prüft die Signatur
 * selbst und trägt erst dann ein (fg_pp_apply → pp_apply). Nie ein Auftrag für den Agent.
 */
const FG_PP_ACTION = 'pp_grant';
/** 🔞 Verified 18+ manuell am Webseiten-Konto ohne Nexus (inc/modules/age18acc.php) – Regeln wie age_grant; Argument „u<Konto> <Tage> <Notiz-Hash>“ */
const FG_ACC18_ACTION = 'age_grant_acc';
const FG_MAINT_ACTION = 'site_maintenance';   // 🔌 Wartungsmodus der Webseite an/aus (Claude-Anfrage; setzt die Webseite selbst, nie der Agent)
const FG_SELF_CLAUDE = 2;           // self_req: Anfrage aus dem Claude-Konnektor „Server-Aktionen“ (nur die Besitzerin entscheidet)
const FG_STATES = ['offen' => 'offen', 'freigegeben' => 'freigegeben', 'abgelehnt' => 'abgelehnt', 'abgelaufen' => 'abgelaufen'];
/** lesbare Namen der Aufträge (Rest: SV_ACTIONS bzw. der Auftragsname) */
const FG_LABELS = [
    'dienst' => 'Dienste (Mastodon/Pixelfed/Darkroom)', 'ghostsky' => 'GhostSky (Konten)', 'matrix_bruecke' => 'GhostChat-Brücken (Discord/Telegram)', 'regeln' => 'Regeln verteilen', 'ssh_key_add' => 'SSH-Schlüssel hinzufügen', 'ssh_key_del' => 'SSH-Schlüssel entfernen', 'ssh_password' => 'SSH-Passwort-Anmeldung umschalten',
    'f2b_unban' => 'IP entsperren (fail2ban)', 'logs' => 'Protokoll ansehen', 'mail_server' => 'Öffentlicher Mailserver an/aus',
    'pel_local_login' => 'Panel: eigene Anmeldung an/aus', 'mstdn_local_login' => 'Mastodon: eigene Anmeldung an/aus',
    'fw_open' => 'Firewall: Port öffnen', 'fw_close' => 'Firewall: Port schließen', 'fw_pelican' => 'Firewall: Spielserver-Ports automatisch',
    'cloud_test' => 'Cloud-Backup testen', 'cloud_upload' => 'Cloud-Backup hochladen', 'cloud_toggle' => 'Cloud-Ziel an/aus', 'cloud_list' => 'Cloud-Ziel auflisten',
    'cloud_edit' => 'Cloud-Ziel ändern', 'cloud_remove' => 'Cloud-Ziel entfernen', 'cloud_add' => 'Cloud-Ziel anlegen', 'cloud_wipe' => 'Alle Cloud-Zugänge löschen',
    'backup_plan' => 'Backup-Plan ändern', 'backup_verify' => 'Neuestes Backup prüfen', 'superuser_add' => 'RootAdmin ernennen', 'superuser_del' => 'RootAdmin entfernen',
    'age_grant' => 'Verified 18+ manuell vergeben (Besitzerin)',
    'pp_grant' => '18++ vergeben (Besitzerin)',
    'age_grant_acc' => 'Verified 18+ manuell vergeben – Konto ohne Nexus (Besitzerin)',
    'darkroom_weich' => 'Darkroom-Sperre auf „weich“ (ohne Recht – Verified 18+ + Zwei-Faktor bleiben; Besitzerin)',
    'strip_an' => '18+ GhostStrip einschalten bzw. Vorschau in Discord erlauben (Besitzerin)',
    'chat18_frei' => '18+ GhostStrip Chat: Räume nach Not-Aus wieder freigeben (Besitzerin)',
    'speicher_test' => 'Zusatzspeicher testen', 'speicher_bereich' => 'Zusatzspeicher: Bereich auslagern/zurückholen',
    'site_maintenance' => 'Wartungsmodus der Webseite an/aus', 'mstdn_quelle' => 'Mastodon-Quelle umschalten (offiziell/GhostNode-Fork)',
    'tempo_status' => 'Speedboost-Stand ansehen', 'mstdn_status' => 'Mastodon-Zustand ansehen',
    'update_commit' => 'Update freigeben (bestimmter Commit, nur Passkey der Besitzerin)',
    'twofa_senken' => '2FA-Schutz senken (Hebel je Rolle, Rechte-Liste oder Anmeldung ohne 2FA; Besitzerin)',
];

function fg_now(): int { return (int)($GLOBALS['__adm_now'] ?? time()); }

/** Tabelle anlegen (idempotent, beide Datenbanken; rein additiv) */
function fg_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('fg_schema', '0') === FG_SCHEMA && in_array('admin_approvals', db_tables($db), true)) { $done = true; return; }
    $db->exec("CREATE TABLE IF NOT EXISTS admin_approvals (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        rid          TEXT NOT NULL,
        job_id       TEXT NOT NULL,
        action       TEXT NOT NULL,
        arg          TEXT NOT NULL DEFAULT '',
        requester_id INTEGER NOT NULL DEFAULT 0,
        requester    TEXT NOT NULL DEFAULT '',
        self_req     INTEGER NOT NULL DEFAULT 0,
        extra        TEXT NOT NULL DEFAULT '',
        created      INTEGER NOT NULL DEFAULT 0,
        expires      INTEGER NOT NULL DEFAULT 0,
        status       TEXT NOT NULL DEFAULT 'offen',
        decided      INTEGER NOT NULL DEFAULT 0,
        decided_by   TEXT NOT NULL DEFAULT '',
        device_id    INTEGER NOT NULL DEFAULT 0,
        key_fp       TEXT NOT NULL DEFAULT '',
        agent_state  TEXT NOT NULL DEFAULT '',
        agent_note   TEXT NOT NULL DEFAULT ''
    )");
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_admin_approvals_rid ON admin_approvals(rid)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_approvals_state ON admin_approvals(status, expires)');
    set_setting('fg_schema', FG_SCHEMA);
    $done = true;
}

/** Stand der Freigabe-Geräte laut Root-Agent: ['state' => aus|an|fehler, 'count' => n, 'fps' => [...], 'error' => ''] */
function fg_approvers(): array {
    $s = function_exists('sv_status') ? sv_status() : null;
    $a = is_array($s['approvers'] ?? null) ? $s['approvers'] : [];
    $fps = array_values(array_filter(array_map('strval', (array)($a['fps'] ?? [])), fn($x) => (bool)preg_match('/^[0-9a-f]{64}$/', $x)));
    $state = in_array($a['state'] ?? '', ['an', 'aus', 'fehler'], true) ? (string)$a['state'] : 'aus';
    if ($state === 'an' && !$fps) $state = 'aus';
    return ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => mb_substr((string)($a['error'] ?? ''), 0, 200)];
}
/**
 * Freigabe-Geräte für eine Aktion von $me in der Zentrale: 👑 RootAdmin in eigener 2FA-Sitzung (roles_root_session, Hauptregel der Besitzerin
 * 2026-12-19 „keine Sicherung innerhalb, nur Login-Schutz“) braucht keine Geräte-Freigabe → ['state' => 'aus', 'root' => true]. Sonst fg_approvers().
 * Gilt nur für Schritte, die die WEBSEITE prüft – Aufträge, deren Freigabe der Root-Agent selbst verlangt (RootAdmin-Aufträge), bleiben.
 */
function fg_approvers_for(?array $me): array {
    if ($me !== null && function_exists('roles_root_session') && roles_root_session($me)) return ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '', 'root' => true];
    return fg_approvers();
}
/** Freigabe-Anfragen möglich? (mindestens ein Gerät auf dem Server eingetragen) */
function fg_active(): bool { return fg_approvers()['state'] === 'an'; }
/** brauchen RootAdmin-Aufträge von RootAdmins eine Geräte-Freigabe? (eingetragen – oder Liste kaputt: dann lehnt der Agent ohnehin ab) */
function fg_required_for_superuser(): bool { return fg_approvers()['state'] !== 'aus'; }

/** Fingerabdruck in Vierergruppen */
function fg_fp_show(string $fp): string { return implode(' ', str_split(strtolower($fp), 4)); }

/** lesbarer Name eines Auftrags */
function fg_label(string $action): string {
    if (strpos($action, 'restart:') === 0) { $s = substr($action, 8); return '↻ Neu starten: ' . (defined('SV_LABELS') ? (SV_LABELS[$s] ?? $s) : $s); }
    if (defined('SV_ACTIONS') && isset(SV_ACTIONS[$action])) return SV_ACTIONS[$action];
    if (isset(FG_LABELS[$action])) return FG_LABELS[$action];
    if (strpos($action, 'dns_') === 0) return 'DNS: ' . str_replace('_', ' ', substr($action, 4));
    return $action;
}

/** Text, den das Gerät signiert (und den der Root-Agent selbst aus der Auftragsdatei nachbaut) */
function fg_canonical(string $rid, string $jobId, string $action, string $arg, string $requester, int $expires): string {
    return FG_SIG_PREFIX . "\n" . $rid . "\n" . $jobId . "\n" . $action . "\n" . $arg . "\n" . $requester . "\n" . $expires;
}

function fg_row(string $rid): ?array {
    if (!preg_match('/^[0-9a-f]{16}$/', $rid)) return null;
    fg_schema();
    $st = site_db()->prepare('SELECT * FROM admin_approvals WHERE rid = ?'); $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}

/**
 * Argument für Protokolle (Audit, Logs – lesen auch Admins ohne Darkroom-Zugang): bei 🔞 Darkroom-Aufgaben aus „🧩 Dienste“ wird der Kontoname
 * durch „[Konto]“ ersetzt (Dienst, Aufgabe und Einstellungen bleiben sichtbar). Alles andere unverändert.
 */
function fg_arg_logged(string $action, string $arg): string {
    if ($action === 'pp_grant' || $action === 'age_grant_acc') return '[Konto]';   // 🔞 18++: wer es bekommt, steht nur im 18+-markierten Protokoll
    if ($action === 'ghostsky') return (string)preg_replace('/^(anlegen [a-z0-9-]+) [0-9a-f]{32}/', '$1', $arg);   // Abholschein gehört nicht ins Protokoll
    if ($action !== 'dienst' || !str_starts_with($arg, 'darkroom ')) return $arg;
    $p = explode(' ', $arg);
    if (isset($p[2]) && in_array($p[1] ?? '', ['suche', 'rolle', 'sperren', 'entsperren', 'bestaetigen', 'freigeben'], true)) $p[2] = '[Konto]';
    return implode(' ', $p);
}
function fg_log(string $what, array $row, ?array $actor, string $detail = '', string $result = 'ok'): void {
    require_once __DIR__ . '/../core/logs.php';
    $arg = fg_arg_logged((string)$row['action'], (string)$row['arg']);
    log_record('rechte', 'Freigabe: ' . $what, ['actor_id' => $actor['id'] ?? null, 'actor' => $actor ? (string)$actor['username'] : 'System', 'target' => '@' . (string)$row['requester'],
        'detail' => fg_label((string)$row['action']) . ($arg !== '' ? ' (' . mb_substr($arg, 0, 80) . ')' : '') . ' · Anfrage ' . $row['rid'] . ($detail !== '' ? ' · ' . $detail : ''),
        'level' => 'warn', 'result' => $result], $actor !== null);
}

/** Anfrage wird nie ausgeführt: abgelegte Angaben außerhalb der Tabelle wegräumen (GhostSky: E-Mail-Adresse eines neuen Kontos) */
function fg_drop_extras(array $r): void {
    if ((string)$r['action'] !== 'ghostsky') return;
    require_once __DIR__ . '/ghostsky.php'; gsky_mail_drop_arg('ghostsky', (string)$r['arg']);
}
/** offene, abgelaufene Anfragen schließen (und protokollieren) → Anzahl */
function fg_expire(): int {
    fg_schema();
    $db = site_db(); $now = fg_now(); $n = 0;
    $st = $db->prepare("SELECT * FROM admin_approvals WHERE status = 'offen' AND expires < ?"); $st->execute([$now]);
    $up = $db->prepare("UPDATE admin_approvals SET status = 'abgelaufen', decided = ?, extra = '' WHERE id = ? AND status = 'offen'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $up->execute([$now, (int)$r['id']]); if ($up->rowCount() === 1) { $n++; fg_drop_extras($r); fg_log('abgelaufen', $r, null, 'nach 10 Minuten ohne Entscheidung'); } }
    $db->prepare('DELETE FROM admin_approvals WHERE created < ?')->execute([$now - 90 * 86400]);   // Verlauf 90 Tage (das Protokoll bleibt)
    return $n;
}

/** „extra“ einer Anfrage: Umschlag (cloud_add) und/oder die Angaben einer manuellen 18+-Freigabe (age_grant) – sonst leer */
function fg_extra_json(array $extra): string {
    $o = [];
    if (isset($extra['seal'])) $o['seal'] = (string)$extra['seal'];
    if (isset($extra['age']) && is_array($extra['age'])) $o['age'] = ['vrc_id' => (string)($extra['age']['vrc_id'] ?? ''), 'days' => (int)($extra['age']['days'] ?? 0),
        'note' => mb_substr((string)($extra['age']['note'] ?? ''), 0, 300), 'by' => mb_substr((string)($extra['age']['by'] ?? ''), 0, 80)];
    if (isset($extra['pp']) && is_array($extra['pp'])) $o['pp'] = ['uid' => (int)($extra['pp']['uid'] ?? 0), 'days' => (int)($extra['pp']['days'] ?? 0),
        'note' => mb_substr((string)($extra['pp']['note'] ?? ''), 0, 300), 'by' => mb_substr((string)($extra['pp']['by'] ?? ''), 0, 80), 'ticket' => (int)($extra['pp']['ticket'] ?? 0)];
    if (isset($extra['acc18']) && is_array($extra['acc18'])) $o['acc18'] = ['uid' => (int)($extra['acc18']['uid'] ?? 0), 'days' => (int)($extra['acc18']['days'] ?? 0),
        'note' => mb_substr((string)($extra['acc18']['note'] ?? ''), 0, 300), 'by' => mb_substr((string)($extra['acc18']['by'] ?? ''), 0, 80)];
    return $o ? json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
}
/** Argument (und damit signierter Text) einer manuellen 18+-Freigabe: VRChat-ID, Tage, die ersten 16 Hex-Zeichen von SHA-256 der Notiz */
function fg_age_arg(string $vrc_id, int $days, string $note): string { return strtolower($vrc_id) . ' ' . $days . ' ' . substr(hash('sha256', $note), 0, 16); }

/**
 * Anfrage anlegen (Prüfungen macht der Aufrufer: fg_request bzw. sv_request). $self: RootAdmin bestätigt eigenen kritischen Auftrag.
 * $extra (nur cloud_add): ['id' => Auftrags-ID, 'seal' => Umschlag] – der Umschlag ist an root verschlüsselt und bleibt höchstens 10 Minuten.
 */
function fg_create(array $me, string $action, string $arg, bool $self, array $extra = [], bool $claude = false): array {
    fg_schema(); fg_expire();
    $db = site_db(); $now = fg_now(); $uid = (int)($me['id'] ?? 0);
    $st = $db->prepare("SELECT * FROM admin_approvals WHERE requester_id = ? AND status = 'offen' ORDER BY id DESC"); $st->execute([$uid]);
    $open = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($open as $o) if ($o['action'] === $action && $o['arg'] === $arg && !$extra) return $o + ['existing' => true];
    if (count($open) >= FG_MAX_OPEN) throw new InvalidArgumentException('Du hast schon ' . FG_MAX_OPEN . ' offene Freigabe-Anfragen – bitte warten, bis sie entschieden oder abgelaufen sind.');
    $rid = bin2hex(random_bytes(8));
    $job = isset($extra['id']) && preg_match('/^[0-9a-f]{16}$/', (string)$extra['id']) ? (string)$extra['id'] : bin2hex(random_bytes(8));
    $db->prepare('INSERT INTO admin_approvals (rid, job_id, action, arg, requester_id, requester, self_req, extra, created, expires) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$rid, $job, $action, $arg, $uid, (string)$me['username'], $claude ? FG_SELF_CLAUDE : ($self ? 1 : 0), fg_extra_json($extra), $now, $now + FG_TTL]);
    $row = fg_row($rid);
    fg_log($claude ? 'von Claude angefragt (Konnektor „Server-Aktionen“, nur die Besitzerin entscheidet)' : ($self ? 'eigene Bestätigung angefragt (RootAdmin-Auftrag)' : 'angefragt'), $row, $me,
        'gilt bis ' . date('H:i', $now + FG_TTL) . ($claude && isset($extra['client']) ? ' · Client „' . mb_substr((string)$extra['client'], 0, 60) . '“' : ''));
    return $row;
}

/**
 * Zentrale: normaler Admin fragt statt des Server-Codes eine Freigabe an. → Meldung
 * Regeln wie sv_request (Recht „System“, Auftrag + Argument gültig, nie RootAdmin-Aufträge), dazu: mindestens ein Freigabe-Gerät eingetragen.
 */
function fg_request(?array $me, string $action, string $arg = ''): string {
    $arg = trim((string)preg_replace('/\s+/', ' ', $arg));
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if (sv_is_superuser($me)) throw new InvalidArgumentException('RootAdmin brauchen für diesen Auftrag keine Freigabe – einfach den Knopf benutzen.');
    if (!in_array('system.manage', (array)($me['permissions'] ?? []), true)) throw new InvalidArgumentException('Server-Aufträge brauchen das Recht „System“ (system.manage).');
    if (!sv_action_known($action)) throw new InvalidArgumentException('Unbekannter Auftrag.');
    if (sv_superuser_only($action, $arg)) throw new InvalidArgumentException('Das dürfen nur RootAdmins – auch mit Freigabe nicht.');
    if (!sv_arg_ok($action, $arg)) throw new InvalidArgumentException('Ungültige Angabe.');
    if ($action === 'nc_tool' && function_exists('nct_request_check')) nct_request_check($arg, null, $me);   // ☁️ geschützte Konten, Step-up, nicht bei Not-Aus
    if ($action === 'ghostsky') { if (!function_exists('gsky_request_check')) throw new InvalidArgumentException('Unbekannter Auftrag.'); gsky_request_check($arg, null, $me); }
    if ($action === 'dienst') { if (!function_exists('dst_request_check')) throw new InvalidArgumentException('Unbekannter Auftrag.'); dst_request_check($arg, null, $me); }   // 🧩 nur RootAdmins/Besitzerin + Step-up
    if ($action === 'regeln' && (!function_exists('rz_arg_is18') || rz_arg_is18($arg))) throw new InvalidArgumentException('18+-Regeln verteilt nur die Besitzerin bzw. RootAdmin – in der Zentrale (Regeln), nie über eine Freigabe.');   // 📜 wie der Agent (gn-regeln-agent)
    if (!fg_active()) throw new InvalidArgumentException('Auf diesem Server ist noch kein Freigabe-Gerät eingetragen (als root: ghostnode freigabe geraet add <fingerabdruck>) – bitte den Server-Code benutzen.');
    if (sv_critical($action) && !sv_stepup_ok($me)) throw new InvalidArgumentException(twofa_admin_reason($me));
    $r = fg_create($me, $action, $arg, false);
    return !empty($r['existing']) ? 'Diese Anfrage wartet schon auf eine Freigabe (bis ' . date('H:i', (int)$r['expires']) . ').'
        : 'Freigabe angefragt – ein RootAdmin bestätigt sie in der Admin-App (Handy/Uhr), gültig bis ' . date('H:i', (int)$r['expires']) . '. Der Stand erscheint unten.';
}

/** 🔞 Darkroom-Aufgabe aus „🧩 Dienste“? (Kontonamen des Darkrooms im Argument) */
function fg_dr_dienst(array $r): bool { return (string)($r['action'] ?? '') === 'dienst' && str_starts_with((string)($r['arg'] ?? ''), 'darkroom '); }
/** 🔞 darf $u Darkroom-Aufgaben sehen/bestätigen? Nur, wer selbst gerade durchs Tor dürfte (dr_deny_reason: Verified 18+, kein Not-Aus/Wartung …) */
function fg_dr_viewer_ok(?array $u): bool {
    try { require_once __DIR__ . '/darkroom.php'; return dr_deny_reason($u) === ''; } catch (Throwable $e) { return false; }
}
/** Anfrage für die App (alles, was das Gerät anzeigt und signiert) */
function fg_out(array $r): array {
    $now = fg_now();
    return ['id' => (string)$r['rid'], 'job_id' => (string)$r['job_id'], 'action' => (string)$r['action'], 'arg' => (string)$r['arg'], 'label' => fg_label((string)$r['action']),
        'requester' => (string)$r['requester'], 'self' => (int)$r['self_req'] === 1, 'via' => (int)$r['self_req'] === FG_SELF_CLAUDE ? 'claude' : '', 'created' => (int)$r['created'], 'expires' => (int)$r['expires'],
        'age' => max(0, $now - (int)$r['created']), 'status' => (string)$r['status'], 'decided_by' => (string)$r['decided_by'], 'agent_state' => (string)$r['agent_state']];
}
/** offene Anfragen (älteste zuerst) */
function fg_open(): array {
    fg_schema(); fg_expire();
    $st = site_db()->prepare("SELECT * FROM admin_approvals WHERE status = 'offen' AND expires >= ? AND action <> 'update_commit' ORDER BY id ASC LIMIT 50"); $st->execute([fg_now()]);   // ⬆️ Update-Freigaben nur per Passkey (Zentrale)
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function fg_open_count(): int { try { return count(fg_open()); } catch (Throwable $e) { return 0; } }
/** letzte Anfragen (für die Zentrale; $uid > 0: nur eigene) */
function fg_recent(int $uid = 0, int $n = 10): array {
    fg_schema();
    $st = site_db()->prepare('SELECT * FROM admin_approvals' . ($uid > 0 ? ' WHERE requester_id = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(50, $n)));
    $st->execute($uid > 0 ? [$uid] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Entscheidung auf dem Gerät (adminapi.php, Freigabe „approve“, nur RootAdmins – geprüft in adm_handle).
 * $approve: Signatur ($sig, Base64) über fg_canonical, mit dem Geräteschlüssel. Die Webseite prüft sie hier schon (Tippfehler/fremde Geräte
 * fallen sofort auf); verbindlich prüft der Root-Agent. → Antwort für die App
 */
function fg_decide(array $u, array $dev, string $rid, bool $approve, string $sig = ''): array {
    require_once __DIR__ . '/admindev.php';
    fg_expire();
    $r = fg_row($rid);
    if (!$r) throw new AdmError(404, 'Anfrage nicht gefunden.');
    if ($r['status'] !== 'offen') throw new AdmError(409, 'Diese Anfrage ist schon ' . (FG_STATES[$r['status']] ?? $r['status']) . '.');
    $now = fg_now();
    if ((int)$r['expires'] < $now) throw new AdmError(409, 'Diese Anfrage ist abgelaufen.');
    if ((string)$r['action'] === 'update_commit') {   // ⬆️ nie auf einem Gerät – nur mit dem Passkey der Besitzerin in der Zentrale
        fg_log('Update-Freigabe: Entscheidung auf einem Gerät abgelehnt (nur Passkey)', $r, $u, adm_device_label($dev), 'abgelehnt');
        throw new AdmError(403, 'Update-Freigaben gehen nur mit dem Passkey der Besitzerin in der Admin-Zentrale.');
    }
    $db = site_db();
    $who = (string)$u['username'] . ' (' . adm_device_label($dev) . ')';
    $age = (string)$r['action'] === FG_AGE_ACTION;
    $dr = (string)$r['action'] === FG_DR_ACTION;
    $tf = (string)$r['action'] === 'twofa_senken';   // 🔐 2FA-Hebel senken (inc/core/twofa.php, TWOFA_FG_ACTION)
    $gs = (string)$r['action'] === FG_STRIP_ACTION;   // 🔞 *** an / Vorschau erlauben (inc/admin/darkroom_card.php)
    $c18 = (string)$r['action'] === FG_CH18_ACTION;   // 🔞 GhostStrip Chat nach Not-Aus freigeben (inc/modules/chat18.php)
    $pp = (string)$r['action'] === FG_PP_ACTION;   // 🔞 18++ vergeben (inc/modules/adultpp.php)
    $acc18 = (string)$r['action'] === FG_ACC18_ACTION;   // 🔞 Verified 18+ am Konto ohne Nexus (inc/modules/age18acc.php)
    if ($age || $dr || $tf || $gs || $c18 || $pp || $acc18) {   // 🔞/🔐 nur die Besitzerin entscheidet – auf ihrem eigenen Gerät, und nur über ihre eigene Anfrage
        $own = adm_owner_id();
        if ($own <= 0 || (int)$u['id'] !== $own || (int)($dev['user_id'] ?? 0) !== $own || (int)$r['requester_id'] !== $own) {
            fg_log(($pp ? '18++' : ($c18 ? 'GhostStrip Chat' : ($gs ? 'GhostStrip' : ($tf ? '2FA-Hebel' : ($dr ? 'Darkroom-Sperre' : '18+-Freigabe'))))) . ': Entscheidung von Nicht-Besitzerin abgelehnt', $r, $u, adm_device_label($dev), 'abgelehnt');
            if ($pp) throw new AdmError(403, '18++ bestätigt nur die Besitzerin auf ihrem eigenen Gerät.');
            if ($acc18) throw new AdmError(403, 'Eine manuelle 18+-Freigabe entscheidet nur die Besitzerin auf ihrem eigenen Gerät.');
            if ($c18) throw new AdmError(403, 'Die 18+-Räume nach einem Not-Aus gibt nur die Besitzerin auf ihrem eigenen Gerät frei.');
            throw new AdmError(403, $gs ? 'GhostStrip schaltet nur die Besitzerin auf ihrem eigenen Gerät frei.' : ($tf ? 'Das Senken des 2FA-Schutzes bestätigt nur die Besitzerin auf ihrem eigenen Gerät.' : ($dr ? 'Die Darkroom-Sperre „weich“ bestätigt nur die Besitzerin auf ihrem eigenen Gerät.' : 'Eine manuelle 18+-Freigabe entscheidet nur die Besitzerin auf ihrem eigenen Gerät.')));
        }
    }
    $claude = (int)$r['self_req'] === FG_SELF_CLAUDE;
    if ($claude) {   // 🔌 Claude-Anfrage: nur die Besitzerin, auf ihrem eigenen Gerät, über ihre eigene Anfrage – nie während Not-Aus
        $own = adm_owner_id();
        if ($own <= 0 || (int)$u['id'] !== $own || (int)($dev['user_id'] ?? 0) !== $own || (int)$r['requester_id'] !== $own) {
            fg_log('Claude-Anfrage: Entscheidung von Nicht-Besitzerin abgelehnt', $r, $u, adm_device_label($dev), 'abgelehnt');
            throw new AdmError(403, 'Anfragen aus dem Claude-Konnektor entscheidet nur die Besitzerin auf ihrem eigenen Gerät.');
        }
        if ($approve && setting('discord_nsfw_off', '') === '1') throw new AdmError(423, 'Not-Aus ist an – Claude-Aktionen werden gerade nicht ausgeführt.');
        if ($approve && site_settings()['maintenance'] && !((string)$r['action'] === FG_MAINT_ACTION && (string)$r['arg'] === 'aus'))
            throw new AdmError(423, 'Wartungsmodus ist an – über Claude geht gerade nur „Wartung aus“.');
    }
    if ($approve && (string)$r['action'] === 'ghostsky') {   // wie beim Auftrag selbst (gsky_request_check): bei Not-Aus nichts, was Schutz senkt
        require_once __DIR__ . '/../admin/ghostsky_tab.php'; require_once __DIR__ . '/nexusacct.php';
        if (gsky_su_only((string)$r['arg']) && nx_panic_on()) throw new AdmError(423, 'Not-Aus ist an – Konten anlegen, entsperren und Handles ändern gehen erst danach wieder.');
    }
    if (fg_dr_dienst($r) && !fg_dr_viewer_ok($u)) {   // 🔞 Darkroom-Konten sieht und bestätigt nur, wer selbst durchs Tor dürfte (auch RootAdmin sonst nicht)
        fg_log('Darkroom-Aufgabe: Entscheidung ohne Darkroom-Zugang abgelehnt', $r, $u, adm_device_label($dev), 'abgelehnt');
        throw new AdmError(403, 'Darkroom-Aufgaben entscheidet nur, wer selbst gerade in den Darkroom dürfte (Verified 18+, kein Not-Aus).');
    }
    if (!$approve) {
        $up = $db->prepare("UPDATE admin_approvals SET status = 'abgelehnt', decided = ?, decided_by = ?, device_id = ?, extra = '' WHERE id = ? AND status = 'offen'");
        $up->execute([$now, mb_substr($who, 0, 120), (int)$dev['id'], (int)$r['id']]);
        if ($up->rowCount() !== 1) throw new AdmError(409, 'Diese Anfrage wurde gerade schon entschieden.');
        fg_drop_extras($r);
        fg_log('abgelehnt', $r, $u, 'auf ' . adm_device_label($dev));
        return ['ok' => true, 'status' => 'abgelehnt', 'message' => 'Abgelehnt – der Auftrag wird nicht ausgeführt.'];
    }
    $pem = adm_pubkey_pem((string)$dev['pubkey']);
    $raw = base64_decode($sig, true);
    $text = fg_canonical((string)$r['rid'], (string)$r['job_id'], (string)$r['action'], (string)$r['arg'], (string)$r['requester'], (int)$r['expires']);
    if ($pem === null || $raw === false || $raw === '' || strlen($sig) > 200 || openssl_verify($text, $raw, $pem, OPENSSL_ALGO_SHA256) !== 1) {
        fg_log('Bestätigung mit ungültiger Signatur', $r, $u, adm_device_label($dev), 'abgelehnt');
        throw new AdmError(400, 'Signatur der Freigabe ungültig – bitte die Liste neu laden und erneut bestätigen.');
    }
    $fp = (string)$dev['key_fp'];
    if (!in_array($fp, fg_approvers()['fps'], true))
        throw new AdmError(403, 'Dieses Gerät ist auf dem Server nicht als Freigabe-Gerät eingetragen. Als root: ghostnode freigabe geraet add ' . fg_fp_show($fp));
    $up = $db->prepare("UPDATE admin_approvals SET status = 'freigegeben', decided = ?, decided_by = ?, device_id = ?, key_fp = ? WHERE id = ? AND status = 'offen'");
    $up->execute([$now, mb_substr($who, 0, 120), (int)$dev['id'], $fp, (int)$r['id']]);
    if ($up->rowCount() !== 1) throw new AdmError(409, 'Diese Anfrage wurde gerade schon entschieden.');
    $extra = json_decode((string)$r['extra'], true);
    if ($age) return fg_age_apply($u, $dev, $r, is_array($extra) ? (array)($extra['age'] ?? []) : [], $fp);
    if ($dr) return fg_dr_apply($u, $dev, $r, $fp);
    if ($tf) return fg_2fa_apply($u, $dev, $r, $fp);
    if ($gs) return fg_strip_apply($u, $dev, $r, $fp);
    if ($c18) return fg_ch18_apply($u, $dev, $r, $fp);
    if ($pp) return fg_pp_apply($u, $dev, $r, is_array($extra) ? (array)($extra['pp'] ?? []) : [], $fp);
    if ($acc18) return fg_acc18_apply($u, $dev, $r, is_array($extra) ? (array)($extra['acc18'] ?? []) : [], $fp);
    if ((string)$r['action'] === FG_MAINT_ACTION) return fg_maint_apply($u, $dev, $r, $fp);
    try {
        sv_job_write((string)$r['job_id'], (string)$r['action'], (string)$r['arg'], (string)$r['requester'], '',
            (is_array($extra) && isset($extra['seal']) ? ['seal' => (string)$extra['seal']] : []) + ($claude ? ['via' => 'claude'] : []),
            ['rid' => (string)$r['rid'], 'key' => $fp, 'sig' => base64_encode($raw), 'exp' => (int)$r['expires'], 'by' => (string)$u['username']]);
    } catch (InvalidArgumentException $e) {
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute([mb_substr($e->getMessage(), 0, 200), (int)$r['id']]);
        fg_log('Auftrag konnte nicht abgelegt werden', $r, $u, $e->getMessage(), 'fehler');
        throw new AdmError(500, $e->getMessage());
    }
    $db->prepare("UPDATE admin_approvals SET extra = '' WHERE id = ?")->execute([(int)$r['id']]);
    fg_log('freigegeben', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '… · Auftrag an den Server übergeben');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – der Server prüft die Signatur selbst und führt den Auftrag innerhalb einer Minute aus.'];
}

/**
 * 🔞 freigegebene manuelle 18+-Anfrage eintragen (Signatur + Fingerabdruck + Besitzerin sind in fg_decide geprüft). Die Angaben aus „extra“
 * müssen genau zum signierten Argument passen (VRChat-ID, Tage, Hash der Notiz). Ergebnis steht in agent_state (fg_sync lässt sie aus).
 */
function fg_age_apply(array $u, array $dev, array $r, array $g, string $fp): array {
    require_once __DIR__ . '/nexusacct.php';
    $db = site_db();
    $vid = strtolower((string)($g['vrc_id'] ?? '')); $days = (int)($g['days'] ?? 0); $note = (string)($g['note'] ?? ''); $by = (string)($g['by'] ?? '');
    $db->prepare("UPDATE admin_approvals SET extra = '' WHERE id = ?")->execute([(int)$r['id']]);
    try {
        if ($vid === '' || $by === '' || !hash_equals((string)$r['arg'], fg_age_arg($vid, $days, $note))) throw new NxError('Die gespeicherten Angaben passen nicht zur bestätigten Anfrage.');
        $until = nx_age_grant_apply($vid, $days, $note, $by);
    } catch (Throwable $e) {
        $msg = $e instanceof NxError ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('18+-Freigabe konnte nicht eingetragen werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ? WHERE id = ?")->execute(['18+ bis ' . date('d.m.Y', $until), (int)$r['id']]);
    nw_log('web:' . $by, 'Besitzerin: Verified 18+ manuell vergeben (Geräte-Freigabe)', $vid, $days . ' Tage');   // Nachweis-Notiz nur im 18+-markierten Protokoll
    require_once __DIR__ . '/../core/logs.php';
    log_record_nsfw('Nexus: 18+ manuell vergeben (Besitzerin, Geräte-Freigabe)', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'target' => $vid,
        'detail' => $days . ' Tage · bis ' . date('d.m.Y', $until) . ' · ' . $note . ' · Gerät ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…', 'level' => 'warn']);
    fg_log('freigegeben (18+ manuell eingetragen)', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – Verified 18+ ist bis ' . date('d.m.Y', $until) . ' eingetragen. NSFW schaltet die Person selbst ein.'];
}

/**
 * 🔞 freigegebene 18++-Vergabe eintragen (Signatur + Fingerabdruck + Besitzerin sind in fg_decide geprüft). Die Angaben aus „extra“ müssen
 * genau zum signierten Argument passen (Konto, Tage, Hash der Notiz); eigene Anfrage der Besitzerin (self_req 1). pp_apply prüft Ziel,
 * Verified 18+ und Not-Aus noch einmal. Ergebnis in agent_state (fg_sync lässt die Zeile aus).
 */
function fg_pp_apply(array $u, array $dev, array $r, array $g, string $fp): array {
    require_once __DIR__ . '/adultpp.php';
    $db = site_db();
    $uid = (int)($g['uid'] ?? 0); $days = (int)($g['days'] ?? 0); $note = (string)($g['note'] ?? ''); $by = (string)($g['by'] ?? ''); $ticket = (int)($g['ticket'] ?? 0);
    $db->prepare("UPDATE admin_approvals SET extra = '' WHERE id = ?")->execute([(int)$r['id']]);
    try {
        if ($uid <= 0 || $by === '' || (int)$r['self_req'] !== 1 || !hash_equals((string)$r['arg'], pp_fg_arg($uid, $days, $note))) throw new PpError('Die gespeicherten Angaben passen nicht zur bestätigten Anfrage.');
        $until = pp_apply($uid, $days, $note, $by, $ticket);
    } catch (Throwable $e) {
        $msg = $e instanceof PpError ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('18++ konnte nicht eingetragen werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ? WHERE id = ?")->execute(['18++ bis ' . date('d.m.Y', $until), (int)$r['id']]);
    pp_log('18++ vergeben (Besitzerin, Geräte-Freigabe)', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'target' => '#' . $uid,
        'detail' => $days . ' Tage · bis ' . date('d.m.Y', $until) . ' · ' . $note . ' · Gerät ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…', 'level' => 'warn']);
    fg_log('freigegeben (18++ eingetragen)', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – 18++ ist bis ' . date('d.m.Y', $until) . ' eingetragen.'];
}

/** 🔞 freigegebene manuelle 18+-Freigabe am Webseiten-Konto eintragen (wie fg_pp_apply; acc18_apply prüft Ziel erneut) */
function fg_acc18_apply(array $u, array $dev, array $r, array $g, string $fp): array {
    require_once __DIR__ . '/age18acc.php';
    $db = site_db();
    $uid = (int)($g['uid'] ?? 0); $days = (int)($g['days'] ?? 0); $note = (string)($g['note'] ?? ''); $by = (string)($g['by'] ?? '');
    $db->prepare("UPDATE admin_approvals SET extra = '' WHERE id = ?")->execute([(int)$r['id']]);
    try {
        if ($uid <= 0 || $by === '' || (int)$r['self_req'] !== 1 || !hash_equals((string)$r['arg'], acc18_fg_arg($uid, $days, $note))) throw new Acc18Error('Die gespeicherten Angaben passen nicht zur bestätigten Anfrage.');
        $until = acc18_apply($uid, $days, $note, $by);
    } catch (Throwable $e) {
        $msg = $e instanceof Acc18Error ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('18+-Freigabe (Konto) konnte nicht eingetragen werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ? WHERE id = ?")->execute(['18+ bis ' . date('d.m.Y', $until), (int)$r['id']]);
    acc18_log('Konto: 18+ manuell vergeben (Besitzerin, Geräte-Freigabe)', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'target' => '#' . $uid,
        'detail' => $days . ' Tage · bis ' . date('d.m.Y', $until) . ' · ' . $note . ' · Gerät ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…', 'level' => 'warn']);
    fg_log('freigegeben (18+ am Konto eingetragen)', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – Verified 18+ ist bis ' . date('d.m.Y', $until) . ' eingetragen. NSFW schaltet die Person selbst ein.'];
}

/**
 * 🔞 freigegebene Darkroom-Sperre „weich“ schalten (Signatur, Fingerabdruck, Besitzerin sind in fg_decide geprüft). Nur das feste Argument
 * „weich“ aus einer eigenen Anfrage der Besitzerin (self_req 1). Ergebnis in agent_state (fg_sync lässt die Zeile aus).
 */
function fg_dr_apply(array $u, array $dev, array $r, string $fp): array {
    $db = site_db();
    try {
        if ((string)$r['arg'] !== 'weich' || (int)$r['self_req'] !== 1) throw new InvalidArgumentException('Ungültige Angabe.');
        require_once __DIR__ . '/darkroom.php';
        dr_sperre_set('weich', $u, 'Zentrale (Besitzerin, Geräte-Freigabe ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…)');
        if (dr_sperre() !== 'weich') throw new RuntimeException('Sperre nicht gespeichert.');
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ?, extra = '' WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('Darkroom-Sperre konnte nicht geschaltet werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ?, extra = '' WHERE id = ?")->execute(['Darkroom-Sperre weich', (int)$r['id']]);
    fg_log('freigegeben (Darkroom-Sperre weich)', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – Darkroom-Sperre ist „weich“ (ohne Recht; Verified 18+ + Zwei-Faktor bleiben Pflicht).'];
}
/**
 * 🔐 freigegebenes Senken des 2FA-Schutzes anwenden (Signatur, Fingerabdruck, Besitzerin sind in fg_decide geprüft). Nur eigene Anfragen der
 * Besitzerin (self_req 1) mit gültigem Argument (twofa_arg_parse). Ergebnis in agent_state (fg_sync lässt die Zeile aus).
 */
function fg_2fa_apply(array $u, array $dev, array $r, string $fp): array {
    $db = site_db();
    try {
        if (!function_exists('twofa_arg_parse')) require_once __DIR__ . '/../core/twofa.php';
        $c = twofa_arg_parse((string)$r['arg']);
        if (!$c || (int)$r['self_req'] !== 1) throw new InvalidArgumentException('Ungültige Angabe.');
        $msg = twofa_apply($c, $u, 'Zentrale (Besitzerin, Geräte-Freigabe ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…)');
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ?, extra = '' WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('2FA-Hebel konnte nicht geändert werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ?, extra = '' WHERE id = ?")->execute([mb_substr(twofa_change_label($c), 0, 200), (int)$r['id']]);
    fg_log('freigegeben (2FA-Hebel gesenkt)', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – ' . ltrim($msg, '✔ ')];
}

/**
 * 🔞 freigegebene „Räume nach Not-Aus freigeben“ anwenden (Signatur, Fingerabdruck, Besitzerin sind in fg_decide geprüft). Nur eigene Anfrage der
 * Besitzerin (self_req 1), Argument genau „frei <aktuelle Freigabe-Nummer>“ (eine ältere Anfrage hebt nie eine neuere Sperre auf), nie während Not-Aus.
 */
function fg_ch18_apply(array $u, array $dev, array $r, string $fp): array {
    $db = site_db();
    try {
        require_once __DIR__ . '/chat18.php';
        if ((int)$r['self_req'] !== 1 || !hash_equals(ch18_fg_arg(), (string)$r['arg'])) throw new InvalidArgumentException('Die Anfrage passt nicht (mehr) zur aktuellen Sperre – bitte neu anfragen.');
        if (!ch18_locked()) throw new InvalidArgumentException('Die Räume sind nicht gesperrt.');
        ch18_unlock($u, 'Geräte-Freigabe ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
        if (ch18_locked()) throw new RuntimeException('Sperre nicht aufgehoben.');
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ?, extra = '' WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('GhostStrip Chat konnte nicht freigegeben werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ?, extra = '' WHERE id = ?")->execute(['18+-Räume freigegeben', (int)$r['id']]);
    fg_log('freigegeben (18+-Räume nach Not-Aus)', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – der nächste Abgleich (≤ 1 min) gibt die 18+-Räume frei und lädt wieder ein.'];
}

/** offene Anfragen „Darkroom-Sperre weich“ abbrechen (beim Schalten auf „hart“) → Anzahl */
function fg_dr_cancel(?array $actor, string $action = FG_DR_ACTION, string $arg = '', string $why = 'Sperre auf hart geschaltet'): int {
    fg_schema();
    $db = site_db(); $n = 0; $now = fg_now();
    $st = $db->prepare("SELECT * FROM admin_approvals WHERE action = ? AND status = 'offen'"); $st->execute([$action]);
    $up = $db->prepare("UPDATE admin_approvals SET status = 'abgelehnt', decided = ?, decided_by = ?, extra = '' WHERE id = ? AND status = 'offen'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($arg !== '' && (string)$r['arg'] !== $arg) continue;
        $up->execute([$now, mb_substr($why, 0, 120), (int)$r['id']]);
        if ($up->rowCount() === 1) { $n++; fg_log('abgebrochen (' . $why . ')', $r, $actor); }
    }
    return $n;
}

/**
 * 🔞 freigegebenes „*** an“ bzw. „Vorschau in Discord erlauben“ schalten (Signatur, Fingerabdruck, Besitzerin sind in fg_decide geprüft). Nur das
 * feste Argument „strip“/„vorschau“ aus einer eigenen Anfrage der Besitzerin (self_req 1). Ergebnis in agent_state (fg_sync lässt die Zeile aus).
 */
function fg_strip_apply(array $u, array $dev, array $r, string $fp): array {
    $db = site_db();
    try {
        if (!in_array((string)$r['arg'], ['strip', 'vorschau'], true) || (int)$r['self_req'] !== 1) throw new InvalidArgumentException('Ungültige Angabe.');
        require_once __DIR__ . '/strip.php';
        $key = (string)$r['arg'] === 'strip' ? STRIP_ON_SETTING : STRIP_PREVIEW_SETTING;
        set_setting($key, '1');
        if (setting($key, '0') !== '1') throw new RuntimeException('Nicht gespeichert.');
        $label = (string)$r['arg'] === 'strip' ? 'GhostStrip an' : 'GhostStrip-Vorschau in Discord erlaubt (Bilder gehen an Discord – US-Anbieter, CLOUD Act)';
        audit('GhostStrip: ' . $label, 'Geräte-Freigabe ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…', 'security', $u);
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.';
        $db->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ?, extra = '' WHERE id = ?")->execute([mb_substr($msg, 0, 200), (int)$r['id']]);
        fg_log('GhostStrip konnte nicht geschaltet werden', $r, $u, $msg, 'fehler');
        throw new AdmError(409, $msg);
    }
    $db->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ?, extra = '' WHERE id = ?")->execute([$label, (int)$r['id']]);
    fg_log('freigegeben (' . $label . ')', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'message' => 'Freigegeben – ' . $label . '.'];
}

/**
 * 🔌 freigegebene „Wartung an/aus“ (nur aus dem Claude-Konnektor, Signatur + Besitzerin in fg_decide geprüft) – setzt die Webseite selbst,
 * genau wie die Admin-App (adm_action 'maintenance'). Ergebnis in agent_state „angewendet“ (fg_sync lässt die Zeile aus).
 */
function fg_maint_apply(array $u, array $dev, array $r, string $fp): array {
    $on = (string)$r['arg'] === 'an';
    if (!in_array((string)$r['arg'], ['an', 'aus'], true) || (int)$r['self_req'] !== FG_SELF_CLAUDE) {
        site_db()->prepare("UPDATE admin_approvals SET agent_state = 'Fehler', agent_note = ? WHERE id = ?")->execute(['Ungültige Angabe.', (int)$r['id']]);
        throw new AdmError(400, 'Ungültige Angabe.');
    }
    set_setting('maintenance', $on ? '1' : '0');
    try { require_once __DIR__ . '/sozapi.php'; sozapi_state_changed('maintenance'); } catch (Throwable $e) { /* GhostSocials-Meldung optional */ }
    if ($on) {   // sofort: ein geplanter Beginn in der Zukunft würde sonst warten
        set_setting('maintenance_from', '');
        $until = strtotime(setting('maintenance_until', '')) ?: 0;
        if ($until > 0 && $until <= fg_now()) set_setting('maintenance_until', '');
    }
    site_db()->prepare("UPDATE admin_approvals SET agent_state = 'angewendet', agent_note = ?, extra = '' WHERE id = ?")->execute([$on ? 'Wartungsmodus an' : 'Wartungsmodus aus', (int)$r['id']]);
    require_once __DIR__ . '/../core/logs.php';
    log_record('einstellung', $on ? 'Wartungsmodus EIN (Claude-Anfrage, Geräte-Freigabe)' : 'Wartungsmodus AUS (Claude-Anfrage, Geräte-Freigabe)', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'level' => 'warn'], true);
    fg_log('freigegeben (Wartungsmodus ' . ($on ? 'an' : 'aus') . ')', $r, $u, 'auf ' . adm_device_label($dev) . ' · Schlüssel ' . substr($fp, 0, 16) . '…');
    return ['ok' => true, 'status' => 'freigegeben', 'maintenance' => $on, 'message' => $on ? 'Freigegeben – Wartungsmodus ist an.' : 'Freigegeben – Wartungsmodus ist aus.'];
}

/** Ergebnis des Agents zu freigegebenen Anfragen übernehmen (angenommen/abgelehnt + Grund) und protokollieren → Anzahl */
function fg_sync(): int {
    fg_schema();
    $db = site_db(); $n = 0;
    $st = $db->prepare("SELECT * FROM admin_approvals WHERE status = 'freigegeben' AND agent_state = '' AND decided >= ?"); $st->execute([fg_now() - 86400]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = SV_DIR . '/results/' . $r['job_id'] . '.json';
        $j = @is_readable($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (!is_array($j) || ($j['state'] ?? '') === 'läuft' || ($j['state'] ?? '') === '') continue;
        $rej = $j['state'] === 'abgelehnt';
        $note = mb_substr(trim((string)($rej ? ($j['out'] ?? '') : ($j['approval'] ?? ''))), 0, 200);
        $db->prepare('UPDATE admin_approvals SET agent_state = ?, agent_note = ? WHERE id = ?')->execute([$rej ? 'abgelehnt' : 'angenommen', $note, (int)$r['id']]);
        fg_log($rej ? 'Server hat abgelehnt' : 'Server hat angenommen', $r, null, $note !== '' ? $note : ('Ergebnis: ' . (string)$j['state']), $rej ? 'abgelehnt' : 'ok');
        $n++;
    }
    return $n;
}
