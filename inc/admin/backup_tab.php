<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – Bereich „💾 Backup“: EINE Stelle für alle Sicherungen.
 *   • Übersicht: letztes Server-Backup, nächster Lauf, Aufbewahrung, letztes Webseiten-Backup, Gesamtzustand (Symbol + Text, nie nur Farbe)
 *   • Server-Backups (/var/backups/ghostnode, vom Root-Agent gemeldet: nur Name/Größe/Zeit) + „Jetzt sichern“ (Agent-Auftrag „backup“)
 *   • Cloud-Ziele (ghostnode cloud …): Test, Jetzt hochladen, An/Aus, Liste (Vergleich mit den lokalen Archiven), Bearbeiten, Entfernen
 *     (optional mit Zugang), alle Zugänge löschen – und neue Ziele ohne Browser-Anmeldung: Hetzner Storage Box/SFTP (der Server erzeugt
 *     einen eigenen SSH-Schlüssel, hier erscheint nur der öffentliche Teil) und S3-kompatibel. Google Drive/OneDrive/Dropbox: nur Terminal.
 *   • Plan & Prüfung: Aufbewahrung + Uhrzeit (ghostnode backup einstellen), neuestes Archiv prüfen (ghostnode backup pruefen – nie entschlüsseln)
 *   • Webseiten-Backups (data/backups): Liste + Aktionen wie bisher im Bereich „System“ (gleiche Rechte, Wiederherstellen nur Besitzer-Konto)
 * Rechte: Ansehen = backup.download (oder system.manage, wie bisher im Server-/System-Bereich). Alles, was am Server etwas auslöst
 * = system.manage + (RootAdmin oder – Besitzerin, 2026-12-05 – normale Admins mit Server-Code des Agents) über sv_request. Zugänge
 * anlegen/löschen nur RootAdmins (SV_SUPERUSER_ONLY, Agent SUPERUSER_ONLY) und zusätzlich IMMER Passwort + 2FA (SV_ALWAYS_STEPUP).
 * S3-Zugang: wird hier nie gespeichert oder protokolliert; er geht nur verschlüsselt (RSA-OAEP an den öffentlichen Schlüssel des Agents
 * aus status.json, gebunden an Auftrag, Ziel und Zeit) in die Auftragsdatei – entschlüsseln kann nur root.
 * Server-Archive werden nie über die Webseite ausgeliefert (sehr groß, enthalten alles; verschlüsselt, Schlüssel nur offline).
 * Eigene Umsetzung für GhostNode.
 */
require_once __DIR__ . '/server_tab.php';

const BK_ADMIN_TABS = ['backup' => ['💾', 'Backup', ['backup.download', 'system.manage']], 'speicher' => ['🗄', 'Speicher', 'system.manage']];   // Schlüssel/Adresse bleiben „backup“ (Links)
/** Aktion des Bereichs → Recht (admin.php: $perm_for + guard_post); RootAdmin und Server-Code prüft sv_request bzw. der Agent */
const BK_ADMIN_ACTIONS = ['bk_do' => 'system.manage', 'bk_plan' => 'system.manage', 'bk_cloud_add' => 'system.manage', 'bk_cloud_edit' => 'system.manage',
    'bk_cloud_remove' => 'system.manage', 'bk_cloud_wipe' => 'system.manage', 'bk_speicher' => 'system.manage'];   // 🗄 Zusatzspeicher (speicher_card.php)
/** erlaubte Knöpfe → Agent-Auftrag */
const BK_DO = ['backup' => 'backup', 'cloud_test' => 'cloud_test', 'cloud_upload' => 'cloud_upload', 'cloud_on' => 'cloud_toggle', 'cloud_off' => 'cloud_toggle',
    'cloud_list' => 'cloud_list', 'verify' => 'backup_verify'];
/** Aufträge, die dieser Bereich in „Letzte Aufträge“ zeigt */
const BK_JOB_ACTIONS = ['backup', 'cloud_test', 'cloud_upload', 'cloud_toggle', 'cloud_list', 'cloud_add', 'cloud_edit', 'cloud_remove', 'cloud_wipe', 'backup_plan', 'backup_verify', 'speicher_test', 'speicher_bereich'];
const BK_CRED_RX = '#^[A-Za-z0-9+/=._~-]{8,128}$#';   // S3-Schlüssel-ID/-Geheimnis (wie cloud_cred_ok im Root-Script)
const BK_DISK_MIN_PCT = 10;   // Warnung, wenn auf dem Backup-Laufwerk weniger frei ist (oder weniger als 2× das neueste Archiv)
const BK_KEEP_DAYS = 14;          // Standard von ghostnode-backup (ältere Agents melden keinen Wert)
const BK_SCHEDULE = [3, 17];      // täglich 03:17 (/etc/cron.d/ghostnode)
const BK_MAX_AGE = 129600;        // 36 h: danach gilt das letzte Server-Backup als zu alt
const BK_WEB_MAX_AGE = 691200;    // 8 Tage: Webseiten-Backup ohne Server-Agent
const BK_ARCHIVE_RX = '/^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?$/';
/** bekannte Hooks in /etc/ghostnode/backup.d (Name der Datei ohne .sh) */
const BK_HOOK_LABELS = ['mastodon' => 'Mastodon', 'mailcow' => 'Mailcow (Mail)', 'pelican' => 'GhostServers (Pelican)', 'sylvan' => 'Sylvan Club (Forum)', 'mailprog' => 'Mail-Programme (Dovecot)', 'dns' => 'Eigene Nameserver (DNS)'];
/** immer enthalten (ghostnode-backup selbst) */
const BK_BASE_PARTS = ['Webseite: Datenbank, data/, uploads/', 'Discord-Bot: Daten', 'Mumble', 'Einstellungen (/etc/ghostnode)'];

/** darf die angemeldete Person den Bereich sehen? */
function bk_tab_visible(): bool { return can('backup.download') || can('system.manage'); }

/** Server-Archive (neueste zuerst): neuer Agent → „backup.archives“, älterer → „backups“ (nur passende Dateinamen) */
function bk_archives(?array $s): array {
    $raw = is_array($s['backup']['archives'] ?? null) ? $s['backup']['archives'] : (is_array($s['backups'] ?? null) ? $s['backups'] : []);
    $out = [];
    foreach (array_slice($raw, 0, 30) as $a) {
        if (!is_array($a)) continue;
        $n = (string)($a['name'] ?? '');
        if (!preg_match(BK_ARCHIVE_RX, $n)) continue;
        $out[] = ['name' => $n, 'size' => is_int($a['size'] ?? null) && $a['size'] >= 0 ? $a['size'] : 0,
            'time' => is_int($a['time'] ?? null) && $a['time'] > 0 ? $a['time'] : 0, 'enc' => str_ends_with($n, '.age')];
    }
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}
/** Laufstand von ghostnode-backup (jeder Aufruf): ['time', 'start', 'state' => laeuft|fertig|offen, 'rc', 'file'] oder null.
 *  „offen“ = nicht zu Ende gekommen (abgebrochen, hart beendet oder Neustart) – mit „file“ lag das Archiv schon, das Hochladen fehlt. */
function bk_run_state(?array $s): ?array {
    $v = $s['backup']['run'] ?? null;
    if (!is_array($v) || !is_int($v['time'] ?? null) || $v['time'] <= 0 || !in_array($v['state'] ?? null, ['laeuft', 'archiv', 'fertig', 'abgebrochen'], true)) return null;
    $state = $v['state'] === 'fertig' ? 'fertig' : (in_array($v['state'], ['laeuft', 'archiv'], true) && ($v['alive'] ?? null) === true ? 'laeuft' : 'offen');
    $file = is_string($v['file'] ?? null) && preg_match(BK_ARCHIVE_RX, $v['file']) ? $v['file'] : '';
    if ($state === 'fertig' && $file === '' && in_array($v['rc'] ?? null, [0, 3, 4], true)) $state = 'offen';   // „gespeichert“ ohne Archiv gibt es nicht
    return ['time' => $v['time'], 'start' => is_int($v['start'] ?? null) ? $v['start'] : $v['time'], 'state' => $state, 'rc' => is_int($v['rc'] ?? null) ? $v['rc'] : null, 'file' => $file];
}
/** Text für einen nicht zu Ende gekommenen Lauf */
function bk_open_text(array $run): string {
    return $run['file'] !== '' ? 'Archiv ' . $run['file'] . ' ist fertig, aber der Lauf (Hochladen) ist nicht zu Ende gekommen – prüfen: ghostnode cloud status, nachholen: ghostnode cloud jetzt.'
        : 'Der letzte Backup-Lauf ist nicht zu Ende gekommen – es entstand kein neues Archiv (ghostnode backup).';
}
/** letzter Lauf von ghostnode-backup (Laufstand, Cron „backup“ oder Auftrag „web-backup“) → ['time', 'rc', 'web', 'state', 'file'] oder null */
function bk_last_run(?array $s): ?array {
    $best = null;
    foreach ((array)($s['cron'] ?? []) as $c) {
        if (!is_array($c) || !in_array($c['name'] ?? '', ['backup', 'web-backup'], true)) continue;
        $t = (int)($c['time'] ?? 0);
        if ($t > 0 && (!$best || $t > $best['time'])) $best = ['time' => $t, 'rc' => (int)($c['rc'] ?? 1), 'web' => ($c['name'] ?? '') === 'web-backup', 'state' => 'fertig', 'file' => ''];
    }
    $run = bk_run_state($s);
    // Ein nicht beendeter Lauf zählt immer (der Cron-Stand stammt dann vom Lauf davor); ein fertiger nur, wenn er neuer ist (z. B. von Hand).
    if ($run && ($run['state'] !== 'fertig' || !$best || $run['time'] > $best['time']))
        $best = ['time' => $run['state'] === 'fertig' ? $run['time'] : $run['start'], 'rc' => $run['state'] === 'fertig' ? ($run['rc'] ?? 1) : null, 'web' => false, 'state' => $run['state'], 'file' => $run['file']];
    return $best;
}
/** Uhrzeit des täglichen Backups [Stunde, Minute] – vom Agent („M H * * *“ aus backup.conf), sonst 03:17 */
function bk_schedule(?array $s): array {
    return preg_match('/^([0-5]?[0-9]) ([01]?[0-9]|2[0-3]) \* \* \*$/', (string)($s['backup']['schedule'] ?? ''), $m) ? [(int)$m[2], (int)$m[1]] : BK_SCHEDULE;
}
function bk_hm(array $hm): string { return sprintf('%02d:%02d', $hm[0], $hm[1]); }
/** nächster planmäßiger Lauf (täglich zur eingestellten Zeit, Serverzeit) */
function bk_next_run(int $now, ?array $hm = null): int {
    [$h, $m] = $hm ?? BK_SCHEDULE;
    $t = mktime($h, $m, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
    return $t > $now ? $t : mktime($h, $m, 0, (int)date('n', $now), (int)date('j', $now) + 1, (int)date('Y', $now));
}
function bk_keep_days(?array $s): int { $k = $s['backup']['keep_days'] ?? null; return is_int($k) && $k > 0 && $k <= 3650 ? $k : BK_KEEP_DAYS; }
/** „Archive nur in der Cloud“: lokal bleibt nur das neueste (ghostnode backup einstellen --nur-cloud=an) */
function bk_local_newest(?array $s): bool { return ($s['backup']['local_newest'] ?? null) === true; }
/** ältere verschlüsselte Archive, die noch lokal liegen – bei „nur Cloud“ warten sie auf den Nachweis ihrer Kopie */
function bk_waiting(array $arch): int { return max(0, count(array_filter($arch, fn($a) => $a['enc'])) - 1); }
/** letzte Prüfung des neuesten Archivs (ghostnode backup pruefen) oder null */
function bk_verify(?array $s): ?array {
    $v = $s['backup']['verify'] ?? null;
    if (!is_array($v) || !is_int($v['time'] ?? null) || !is_int($v['rc'] ?? null)) return null;
    return ['time' => $v['time'], 'rc' => $v['rc'], 'file' => is_string($v['file'] ?? null) && preg_match(BK_ARCHIVE_RX, $v['file']) ? $v['file'] : '',
        'size' => is_int($v['size'] ?? null) ? $v['size'] : 0, 'msg' => mb_substr((string)($v['msg'] ?? ''), 0, 300)];
}
/** letzter Rückspiel-Test (ghostnode backup test) oder null – $hand: der Test von Hand statt des monatlichen */
function bk_restoretest(?array $s, bool $hand = false): ?array {
    $v = $s['backup'][$hand ? 'restoretest_hand' : 'restoretest'] ?? null;
    if (!is_array($v) || !is_int($v['time'] ?? null) || !is_int($v['rc'] ?? null)) return null;
    $state = in_array($v['state'] ?? '', ['laeuft', 'abgebrochen', 'uebersprungen'], true) ? $v['state'] : '';
    return ['time' => $v['time'], 'rc' => $v['rc'], 'state' => $state, 'msg' => mb_substr((string)($v['msg'] ?? ''), 0, 300)];
}
/** öffentlicher Schlüssel des Agents für verschlüsselte Zugänge (PEM) oder '' – nur RSA ≥ 3072 Bit */
function bk_seal_pub(?array $s): string {
    $p = (string)($s['seal_pub'] ?? '');
    if (!preg_match('#^-----BEGIN PUBLIC KEY-----\n[A-Za-z0-9+/=\n]{300,1200}-----END PUBLIC KEY-----\n?$#', $p) || !function_exists('openssl_pkey_get_public')) return '';
    $k = @openssl_pkey_get_public($p);
    $d = $k ? openssl_pkey_get_details($k) : null;
    return $d && ($d['type'] ?? -1) === OPENSSL_KEYTYPE_RSA && ($d['bits'] ?? 0) >= 3072 ? $p : '';
}
/** Zugang für genau diesen Auftrag verschlüsseln (RSA-OAEP) → Base64; Klartext wird danach überschrieben */
function bk_seal(string $pem, string $rid, string $name, string $kid, string $sec): string {
    $plain = json_encode(['rid' => $rid, 'n' => $name, 'ts' => time(), 'k' => $kid, 's' => $sec]);
    $ok = @openssl_public_encrypt($plain, $ct, openssl_pkey_get_public($pem), OPENSSL_PKCS1_OAEP_PADDING);
    if (function_exists('sodium_memzero')) sodium_memzero($plain);
    if (!$ok || !is_string($ct)) throw new InvalidArgumentException('Zugang ließ sich nicht verschlüsseln – nichts gesendet.');
    return base64_encode($ct);
}
/** Hooks (Name → Bezeichnung); unbekannte Namen bleiben als Name stehen */
function bk_hooks(?array $s): array {
    $out = [];
    foreach (array_slice((array)($s['backup']['hooks'] ?? []), 0, 20) as $h) if (is_string($h) && preg_match('/^[a-z0-9_-]{1,40}$/', $h)) $out[$h] = BK_HOOK_LABELS[$h] ?? $h;
    return $out;
}

/**
 * Gesamtzustand: ['level' => ok|warn|bad, 'items' => [[Stufe, Text], …]].
 * Mit Agent zählen Server-Backup, Verschlüsselung und Cloud-Kopie; ohne Agent (Webhosting) die Webseiten-Backups.
 */
function bk_health(?array $s, array $web, int $now): array {
    $it = [];
    if ($s) {
        if ($now - (int)($s['time'] ?? 0) > 180) $it[] = ['warn', 'Server-Status ist veraltet – läuft der Agent?'];
        $arch = bk_archives($s); $last = bk_last_run($s);
        if (!$arch) $it[] = ['bad', 'Noch kein Server-Backup vorhanden.'];
        elseif ($now - $arch[0]['time'] > BK_MAX_AGE) $it[] = ['bad', 'Letztes Server-Backup ist älter als 36 Stunden.'];
        if ($last && $last['state'] === 'offen') $it[] = [$last['file'] !== '' ? 'warn' : 'bad', bk_open_text($last)];
        elseif ($last && $last['state'] === 'laeuft') { if ($now - $last['time'] > 21600) $it[] = ['warn', 'Ein Backup-Lauf läuft seit mehr als 6 Stunden.']; }
        elseif ($last && !in_array($last['rc'], [0, 3], true)) $it[] = ['bad', 'Letzter Backup-Lauf fehlgeschlagen (Code ' . $last['rc'] . ').'];
        elseif ($last && $last['rc'] === 3) $it[] = ['warn', 'Backup gespeichert, aber die SQLite-Kopie der Webseiten-Datenbank fehlt (Grund im Protokoll des Laufs).'];
        if (($s['backup']['recipients'] ?? null) === false && !($arch && !$arch[0]['enc'])) $it[] = ['bad', 'Kein age-Schlüssel eingetragen – das nächste Backup wird unverschlüsselt. Öffentlichen Schlüssel (age1…) in /etc/ghostnode/backup-recipients.txt eintragen (server/SECURITY.md).'];
        $dk = $s['backup']['disk'] ?? null;
        if (is_array($dk) && is_int($dk['total'] ?? null) && is_int($dk['free'] ?? null) && $dk['total'] > 0
            && ($dk['free'] * 100 < $dk['total'] * BK_DISK_MIN_PCT || ($arch && $dk['free'] < 2 * $arch[0]['size'])))
            $it[] = ['warn', 'Wenig Platz für Backups: noch ' . sv_bytes((float)$dk['free']) . ' frei – ' . (bk_local_newest($s) ? 'wartende Archive prüfen (ghostnode backup aufraeumen)' : 'Aufbewahrung verkürzen (Plan & Prüfung)') . ' oder Platte vergrößern.'];
        $vf = bk_verify($s);
        if ($vf && $arch && $vf['file'] === $arch[0]['name'] && $vf['rc'] !== 0) $it[] = [$vf['rc'] === 1 ? 'bad' : 'warn', 'Prüfung des neuesten Archivs: ' . $vf['msg']];
        $rt = bk_restoretest($s);
        if ($rt && $rt['state'] === 'laeuft') {   // ein laufender Test ist kein Problem – erst, wenn er seit Stunden „läuft“, wurde er hart beendet
            if ($now - $rt['time'] > 7200) $it[] = ['warn', 'Rückspiel-Test: wurde hart beendet (läuft laut Stand seit Stunden).'];
        } elseif ($rt && $rt['rc'] !== 0) $it[] = [$rt['rc'] === 1 ? 'bad' : 'warn', 'Rückspiel-Test: ' . $rt['msg']];
        elseif ($rt && $now - $rt['time'] > 75 * 86400) $it[] = ['warn', 'Der letzte Rückspiel-Test ist älter als zwei Monate (ghostnode backup test).'];
        if ($arch && !$arch[0]['enc']) $it[] = ['bad', 'Neuestes Server-Backup ist unverschlüsselt. Beheben: öffentlichen age-Schlüssel (age1…) in /etc/ghostnode/backup-recipients.txt eintragen (Anleitung: server/SECURITY.md), dann „ghostnode backup“ ausführen. Unverschlüsselte Backups lädt die Cloud-Kopie nie hoch.'];
        $targets = sv_cloud_targets($s['cloud'] ?? null);
        $on = array_values(array_filter($targets, fn($t) => $t['enabled']));
        if (!$on) $it[] = ['warn', $targets ? 'Alle Cloud-Ziele sind aus – die Backups liegen nur auf diesem Server.' : 'Keine Cloud-Kopie eingerichtet – die Backups liegen nur auf diesem Server.'];
        if (!$on && bk_local_newest($s)) $it[] = ['warn', '„Archive nur in der Cloud“ ist an, aber kein Ziel eingeschaltet – lokal wird nichts aufgeräumt.'];
        foreach ($on as $t) {
            if ($t['rc'] !== null && $t['rc'] !== 0) $it[] = ['warn', 'Cloud-Ziel „' . $t['name'] . '“: letzter Upload fehlgeschlagen.'];
            elseif ($t['ok_time'] === 0 || $now - $t['ok_time'] > CLOUD_CARD_MAX_AGE) $it[] = ['warn', 'Cloud-Ziel „' . $t['name'] . '“: seit mehr als 2 Tagen keine erfolgreiche Kopie.'];
        }
    } else {
        if (!$web) $it[] = ['bad', 'Noch kein Webseiten-Backup vorhanden.'];
        elseif ($now - (int)$web[0]['time'] > BK_WEB_MAX_AGE) $it[] = ['warn', 'Letztes Webseiten-Backup ist älter als 8 Tage – Aufgabe „Automatisches Backup“ einschalten.'];
    }
    $lvl = 'ok';
    foreach ($it as [$l]) if ($l === 'bad') { $lvl = 'bad'; break; } elseif ($l === 'warn') $lvl = 'warn';
    return ['level' => $lvl, 'items' => $it];
}

/** Knopf-Recht: [darf auslösen, Grund für gesperrte Knöpfe] */
function bk_can_act(): array {
    $u = current_user();
    if (!can('system.manage')) return [false, 'Nur mit dem Recht „System“ (system.manage)'];
    if (!$u || !empty($u['preview'])) return [false, 'Nicht während „Ansicht als Rolle“'];
    if (!sv_can_act($u)) return [false, 'Nur RootAdmins oder Admins mit Server-Code (ghostnode rootadmin @name bzw. ghostnode agent-2fa)'];   // 2026-12-05: normale Admins nur mit Server-Code
    return [true, ''];
}
/** Feld „Server-Code“ – nur für normale Admins (RootAdmin brauchen keinen) */
function bk_otp_field(string $action): string {
    return sv_needs_code($action) ? '<input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" size="7" required placeholder="Server-Code" aria-label="Server-Code (6 Ziffern)" style="width:7.5em"> ' : '';
}

/** gemeldetes Ziel NAME oder Fehler (mit Sicherheits-Eintrag) */
function bk_target(string $name): array {
    $name = trim($name);
    foreach (sv_cloud_targets(sv_status()['cloud'] ?? null) as $x) if ($x['name'] === $name && preg_match(CLOUD_NAME_RX, $name)) return $x;
    audit('Backup: Cloud-Auftrag abgelehnt', 'unbekanntes Ziel ' . mb_substr($name, 0, 40), 'security');
    throw new InvalidArgumentException('Dieses Cloud-Ziel gibt es nicht. Neue Ziele: „＋ Cloud-Ziel hinzufügen“ oder auf dem Server: ghostnode cloud einrichten NAME');
}
/** ein Feld prüfen → Wert oder verständlicher Fehler (Wert wird nie in die Meldung übernommen, wenn er geheim sein könnte) */
function bk_field(string $k, string $v, string $label): string {
    if (!sv_cloud_val_ok($k, $v)) throw new InvalidArgumentException('Ungültige Angabe: ' . $label . '.');
    return $v;
}
/** Zugänge anlegen/löschen: immer Passwort + 2FA (zusätzlich zum Server-Code des Agents) */
/** neue Ziele / alle Zugänge löschen / Zugang mit entfernen: nur RootAdmins (Besitzerin, 2026-12-05 – auch mit Server-Code nie normale Admins; Agent: SUPERUSER_ONLY) */
function bk_need_superuser(): void {
    if (!sv_is_superuser()) throw new InvalidArgumentException('Cloud-Zugänge anlegen oder löschen dürfen nur RootAdmins – auch mit Server-Code nicht (als root: ghostnode rootadmin @name).');
}
function bk_need_stepup(): void {
    if (!sv_stepup_ok(null, 'zugaenge')) throw new InvalidArgumentException(twofa_admin_reason(current_user()));   // 🛡 #115: eigenes GhostVPN-Gerät ersetzt den Code
}

/** POST: nur die Aktionen aus BK_ADMIN_ACTIONS → sv_request (RootAdmin, Argumente, Step-up, Server-Code, Agent-Ordner, Audit) */
function admin_bk_post(string $act, array $in): string {
    if (!isset(BK_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $u = current_user();
    if (!$u || !empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    $otp = (string)($in['otp'] ?? '');
    switch ($act) {
        case 'bk_plan':   // Aufbewahrung (3–365 Tage) + Uhrzeit des täglichen Backups
            $o = [];
            $d = trim((string)($in['tage'] ?? '')); $z = trim((string)($in['zeit'] ?? ''));
            if ($d !== '') { if (!preg_match('/^[1-9][0-9]{0,2}$/', $d) || (int)$d < 3 || (int)$d > 365) throw new InvalidArgumentException('Aufbewahrung: 3 bis 365 Tage.'); $o[] = 'tage=' . (int)$d; }
            if ($z !== '') { if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $z)) throw new InvalidArgumentException('Uhrzeit: HH:MM (00:00–23:59).'); $o[] = 'zeit=' . $z; }
            if (!$o) throw new InvalidArgumentException('Nichts zu ändern.');
            return sv_request('backup_plan', implode(' ', $o), $otp);
        case 'bk_cloud_edit':
            $t = bk_target((string)($in['target'] ?? ''));
            $o = ['dir=' . bk_field('dir', ltrim(trim((string)($in['dir'] ?? '')), '/'), 'Ordner'), 'keep=' . bk_field('keep', trim((string)($in['keep'] ?? '')), 'Tage (1–365)')];
            $bw = trim((string)($in['bw'] ?? '')); $o[] = 'bw=' . bk_field('bw', $bw === '' ? '-' : $bw, 'Bandbreite (z. B. 10M)');
            if (in_array($t['type'], ['s3', 'b2'], true)) $o[] = 'lock=' . bk_field('lock', trim((string)($in['lock'] ?? '0')), 'Object-Lock-Tage (0–3650)');
            return sv_request('cloud_edit', $t['name'] . ' ' . implode(' ', $o), $otp);
        case 'bk_cloud_remove':
            $t = bk_target((string)($in['target'] ?? ''));
            if ((string)($in['confirm'] ?? '') !== $t['name']) throw new InvalidArgumentException('Zum Entfernen den Namen des Ziels genau eintippen.');
            if (!empty($in['zugang'])) bk_need_superuser();
            bk_need_stepup();
            return sv_request('cloud_remove', $t['name'] . (!empty($in['zugang']) ? ' zugang' : ''), $otp);
        case 'bk_cloud_wipe':
            if ((string)($in['confirm'] ?? '') !== 'LÖSCHEN') throw new InvalidArgumentException('Zum Bestätigen LÖSCHEN eintippen.');
            bk_need_superuser(); bk_need_stepup();
            return sv_request('cloud_wipe', 'alle', $otp);
        case 'bk_cloud_add':
            return bk_cloud_add($in, $otp);
        case 'bk_speicher':   // 🗄 Zusatzspeicher: test | an | aus | alle
            return bk_speicher_post($in, $otp);
    }
    // bk_do: Knöpfe aus BK_DO
    $do = (string)($in['do'] ?? '');
    if (!isset(BK_DO[$do])) throw new InvalidArgumentException('Unbekannter Auftrag.');
    if ($do === 'backup' || $do === 'verify') return sv_request(BK_DO[$do], '', $otp);
    $t = bk_target((string)($in['target'] ?? ''));
    $name = $t['name'];
    if ($do === 'cloud_upload' && !$t['enabled']) throw new InvalidArgumentException('Ziel „' . $name . '“ ist aus – erst einschalten.');
    if ($do === 'cloud_on' && $t['enabled']) return 'Ziel „' . $name . '“ ist schon an.';
    if ($do === 'cloud_off' && !$t['enabled']) return 'Ziel „' . $name . '“ ist schon aus.';
    $arg = $do === 'cloud_on' ? $name . ' an' : ($do === 'cloud_off' ? $name . ' aus' : $name);
    return sv_request(BK_DO[$do], $arg, $otp);
}

/** neues Ziel ohne Browser-Anmeldung: Storage Box/SFTP (Schlüssel erzeugt der Server) oder S3 (Zugang nur verschlüsselt an den Agent) */
function bk_cloud_add(array $in, string $otp): string {
    $typ = (string)($in['typ'] ?? '');
    if (!in_array($typ, ['sftp', 's3'], true)) throw new InvalidArgumentException('Google Drive, OneDrive und Dropbox brauchen eine Anmeldung im Browser – nur auf dem Server: ghostnode cloud einrichten NAME');
    bk_need_superuser();
    $name = trim((string)($in['name'] ?? ''));
    if (!preg_match(CLOUD_NAME_RX, $name)) throw new InvalidArgumentException('Name: Buchstaben, Ziffern, _ und -, höchstens 32 Zeichen (z. B. storagebox).');
    if (in_array($name, sv_cloud_names(sv_status()['cloud'] ?? null), true)) throw new InvalidArgumentException('Ein Ziel „' . $name . '“ gibt es schon – unten bearbeiten.');
    $dir = ltrim(trim((string)($in['dir'] ?? '')), '/'); if ($dir === '') $dir = 'ghostnode-backups';
    $or = fn(string $k, string $def) => ($v = trim((string)($in[$k] ?? ''))) === '' ? $def : $v;   // leer → Vorgabe („0“ bleibt „0“)
    $o = ['dir=' . bk_field('dir', $dir, 'Ordner'), 'keep=' . bk_field('keep', $or('keep', '14'), 'Tage (1–365)')];
    $bw = trim((string)($in['bw'] ?? '')); if ($bw !== '') $o[] = 'bw=' . bk_field('bw', $bw, 'Bandbreite (z. B. 10M)');
    $extra = [];
    if ($typ === 'sftp') {
        $o[] = 'host=' . bk_field('host', strtolower(trim((string)($in['host'] ?? ''))), 'Host (z. B. u123456.your-storagebox.de)');
        $o[] = 'user=' . bk_field('user', trim((string)($in['user'] ?? '')), 'Benutzer (z. B. u123456)');
        $o[] = 'port=' . bk_field('port', $or('port', '23'), 'Port');
        bk_need_stepup();
    } else {
        $ep = strtolower(trim((string)($in['endpoint'] ?? '')));
        if (str_starts_with($ep, 'http://')) throw new InvalidArgumentException('Endpoint nur mit https.');
        $ep = rtrim(preg_replace('#^https://#', '', $ep), '/');
        $o[] = 'endpoint=' . bk_field('endpoint', $ep, 'Endpoint (z. B. fsn1.your-objectstorage.com)');
        $rg = strtolower(trim((string)($in['region'] ?? ''))); if ($rg !== '') $o[] = 'region=' . bk_field('region', $rg, 'Region');
        $o[] = 'lock=' . bk_field('lock', $or('lock', '0'), 'Object-Lock-Tage (0–3650)');
        $kid = trim((string)($in['s3_key'] ?? '')); $sec = (string)($in['s3_secret'] ?? '');
        unset($_POST['s3_secret'], $_REQUEST['s3_secret']);
        if (!preg_match(BK_CRED_RX, $kid) || !preg_match(BK_CRED_RX, $sec)) { $sec = ''; throw new InvalidArgumentException('S3-Zugang ungültig: Schlüssel-ID und Geheimnis je 8–128 Zeichen (Buchstaben, Ziffern, + / = . _ ~ -).'); }
        bk_need_stepup();
        $pem = bk_seal_pub(sv_status());
        if ($pem === '') { $sec = ''; throw new InvalidArgumentException('Der Server meldet noch keinen Schlüssel für verschlüsselte Zugänge – bitte „ghostnode update“ auf dem Server ausführen.'); }
        $rid = bin2hex(random_bytes(8));
        try { $extra = ['id' => $rid, 'seal' => bk_seal($pem, $rid, $name, $kid, $sec)]; }
        finally { if (function_exists('sodium_memzero')) sodium_memzero($sec); else $sec = ''; }
    }
    $msg = sv_request('cloud_add', $name . ' ' . $typ . ' ' . implode(' ', $o), $otp, null, $extra);
    audit('Backup: Cloud-Ziel anlegen', $name . ' (' . ($typ === 'sftp' ? 'Storage Box/SFTP' : 'S3') . ')', 'security');
    return $msg . ($typ === 'sftp' ? ' Danach erscheint unten der öffentliche Schlüssel für die Storage Box.' : ' Der Server testet die Verbindung und schaltet das Ziel bei Erfolg ein.');
}

// ---------------------------------------------------------------- Karten
function bk_when(int $t): string { return $t > 0 ? e(date('d.m.Y H:i', $t)) : 'noch nie'; }

/** $limited: Person ohne system.manage – nur Webseiten-Backups (Server-/Cloud-Details brauchen das Recht „System“) */
function bk_overview_card(?array $s, array $web, int $now, bool $limited = false): string {
    if ($limited) $s = null;
    $hl = bk_health($s, $web, $now);
    [$cls, $sym, $txt] = ['ok' => ['sv-ok', '✔', 'Alles in Ordnung'], 'warn' => ['sv-warn', '▲', 'Achtung – bitte prüfen'], 'bad' => ['sv-bad', '✖', 'Handlungsbedarf']][$hl['level']];
    $h = '<div class="panel sz-xl bk-ov"><div class="panel-title"><span>// Übersicht</span><span class="bk-health ' . $cls . '" role="status"><span aria-hidden="true">' . gn_sym((string)$sym) . '</span> ' . $txt . '</span></div><div class="bk-kv">';
    if ($s) {
        $arch = bk_archives($s); $last = bk_last_run($s); $a0 = $arch[0] ?? null;
        $state = !$last ? ['', '–'] : ($last['state'] === 'offen' ? ['sv-warn', '▲ nicht zu Ende gekommen' . ($last['file'] !== '' ? ' (Archiv fertig)' : '')]
            : ($last['state'] === 'laeuft' ? ['', 'läuft noch'] : ($last['rc'] === 0 ? ['sv-ok', 'ok'] : ($last['rc'] === 3 ? ['sv-warn', '▲ ok, SQLite-Kopie fehlte'] : ['sv-bad', 'Fehler (Code ' . $last['rc'] . ')']))));
        $h .= '<div class="sv-k"><span>Letztes Server-Backup</span><b>' . ($a0 ? bk_when($a0['time']) . ' · ' . e(sv_bytes((float)$a0['size'])) . ($a0['enc'] ? ' · verschlüsselt' : ' · unverschlüsselt') : 'noch keins') . '</b></div>'
            . '<div class="sv-k"><span>Letzter Lauf</span><b class="' . $state[0] . '">' . ($last ? bk_when($last['time']) . ' · ' : '') . $state[1] . '</b></div>'
            . '<div class="sv-k"><span>Nächster Lauf</span><b>' . bk_when(bk_next_run($now, bk_schedule($s))) . ' (täglich ' . bk_hm(bk_schedule($s)) . ')</b></div>'
            . '<div class="sv-k"><span>Aufbewahrung Server</span><b>' . (bk_local_newest($s) ? 'nur das neueste · ' . bk_waiting($arch) . ' warten auf ihre Kopie' : bk_keep_days($s) . ' Tage · ' . count($arch) . ' Archive') . '</b></div>';
        $targets = sv_cloud_targets($s['cloud'] ?? null);
        $on = array_filter($targets, fn($t) => $t['enabled']);
        $okt = max(array_merge([0], array_column($on, 'ok_time')));
        $h .= '<div class="sv-k"><span>Cloud-Kopie</span><b>' . ($targets ? count($on) . ' von ' . count($targets) . ' Zielen an · letzter Erfolg ' . bk_when($okt) : 'nicht eingerichtet') . '</b></div>';
    } elseif ($limited) {
        $h .= '<div class="sv-k"><span>Server-Backups</span><b>Details nur mit dem Recht „System“</b></div>';
    } else {
        $h .= '<div class="sv-k"><span>Server-Backups</span><b>nur auf dem GhostNode-Root-Server</b></div>';
    }
    $w0 = $web[0] ?? null;
    $h .= '<div class="sv-k"><span>Letztes Webseiten-Backup</span><b>' . ($w0 ? bk_when((int)$w0['time']) . ' · ' . e(sv_bytes((float)$w0['size'])) : 'noch keins') . '</b></div>'
        . '<div class="sv-k"><span>Aufbewahrung Webseite</span><b>die neuesten ' . max(1, (int)setting('backup_keep', '7')) . ' · ' . count($web) . ' vorhanden</b></div></div>';
    if ($hl['items']) {
        $h .= '<ul class="bk-issues">';
        foreach ($hl['items'] as [$l, $t]) $h .= '<li class="' . ($l === 'bad' ? 'sv-bad' : 'sv-warn') . '"><span aria-hidden="true">' . ($l === 'bad' ? gn_ui('fehler') : '▲') . '</span> ' . e($t) . '</li>';
        $h .= '</ul>';
    } else $h .= $s ? '<p class="sv-ok small"><span aria-hidden="true">' . gn_ui('ok') . '</span> Server-Backup aktuell, verschlüsselt und in der Cloud.</p>' : '<p class="sv-ok small"><span aria-hidden="true">' . gn_ui('ok') . '</span> Webseiten-Backup aktuell.</p>';
    return $h . '</div>';
}

function bk_server_card(array $s, array $pend): string {
    [$can, $why] = bk_can_act();
    $arch = bk_archives($s);
    $total = is_int($s['backup']['total'] ?? null) ? $s['backup']['total'] : array_sum(array_column($arch, 'size'));
    $h = '<div class="panel sz-l"><div class="panel-title"><span>// Server-Backups</span><span class="muted small">' . e((string)($s['backup']['dir'] ?? '/var/backups/ghostnode')) . ' · ' . count($arch) . ' · ' . e(sv_bytes((float)$total)) . '</span></div>';
    $h .= '<div class="sv-p-scroll"><table class="sv-t bk-t"><thead><tr><th scope="col">Archiv</th><th scope="col">Datum</th><th scope="col">Größe</th><th scope="col">Schutz</th></tr></thead><tbody>';
    foreach (array_slice($arch, 0, 15) as $a)
        $h .= '<tr><td><code>' . e($a['name']) . '</code></td><td>' . bk_when($a['time']) . '</td><td>' . e(sv_bytes((float)$a['size'])) . '</td><td class="' . ($a['enc'] ? 'sv-ok' : 'sv-warn') . '">' . ($a['enc'] ? 'verschlüsselt' : 'unverschlüsselt') . '</td></tr>';
    if (!$arch) $h .= '<tr><td colspan="4" class="muted">Noch keine Archive.</td></tr>';
    $h .= '</tbody></table></div>';
    if (bk_local_newest($s)) $h .= '<p class="muted small">„Archive nur in der Cloud“ ist an: lokal bleibt das neueste, ältere werden gelöscht, sobald ihre Kopie im Cloud-Ziel nachgewiesen ist.</p>';
    $h .= '<p class="muted small">' . (bk_local_newest($s) ? 'Auf dem Server sind die Archive nur für root lesbar' : 'Die Archive liegen nur auf dem Server (nur root)') . ' und werden mit age verschlüsselt – der private Schlüssel liegt nie auf dem Server. Sie enthalten alles und sind sehr groß, deshalb gibt es <b>keinen Download über die Webseite</b>. Holen: per SSH/SFTP aus <code>/var/backups/ghostnode</code> oder aus einem Cloud-Ziel.</p>';
    $wait = array_filter($pend, fn($p) => ($p['action'] ?? '') === 'backup');
    $h .= '<div class="bk-row">';
    if ($can) $h .= '<form method="POST"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_do"><input type="hidden" name="do" value="backup">'
        . bk_otp_field('backup') . '<button class="btn btn-sm btn-gold">Jetzt sichern</button></form>';
    else $h .= '<button class="btn btn-sm" disabled title="' . e($why) . '">Jetzt sichern</button> <span class="muted small">' . e($why) . '</span>';
    if ($wait) $h .= '<span class="sv-warn small">Backup-Auftrag wartet – der Server holt ihn innerhalb einer Minute ab.</span>';
    return $h . '</div></div>';
}

function bk_parts_card(array $s): string {
    $h = '<div class="panel sz-s"><div class="panel-title"><span>// Enthalten</span></div><ul class="bk-list">';
    foreach (BK_BASE_PARTS as $p) $h .= '<li>' . gn_ui('ok') . ' ' . e($p) . '</li>';
    foreach (bk_hooks($s) as $k => $l) $h .= '<li>' . gn_ui('ok') . ' ' . e($l) . (isset(BK_HOOK_LABELS[$k]) ? '' : ' <span class="muted small">(backup.d/' . e($k) . '.sh)</span>') . '</li>';
    $h .= '</ul>';
    if (!isset($s['backup']['hooks'])) $h .= '<p class="muted small">Zusatzteile (Mastodon, Mailcow, Pelican …) meldet der Agent nach dem nächsten <code>ghostnode update</code>.</p>';
    return $h . '<p class="muted small">Zusatzrollen hängen sich über <code>/etc/ghostnode/backup.d/*.sh</code> ein. Pelican-Gameserver sichert das Panel selbst.</p></div>';
}

function bk_cloud_card(array $s, int $now): string {
    [$can, $why] = bk_can_act();
    $c = $s['cloud'] ?? null;
    $targets = sv_cloud_targets($c);
    $h = '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('ghostcloud', 22) . ' Cloud-Ziele</span><span class="muted small">' . ($targets ? count(array_filter($targets, fn($t) => $t['enabled'])) . ' von ' . count($targets) . ' Zielen an' : 'nicht eingerichtet') . '</span></div>';
    if (!$targets) return $h . '<p class="muted">Noch kein Cloud-Ziel. Eine zweite, verschlüsselte Kopie in Google Drive, OneDrive, Dropbox, S3/B2 oder einer Storage Box schützt auch, wenn der Server ausfällt.</p>'
        . '<p class="muted small">Einrichten nur im Terminal des Servers (rclone fragt den Zugang interaktiv ab): <code>ghostnode cloud einrichten NAME</code></p></div>';
    $h .= '<div class="sv-p-scroll"><table class="sv-t bk-t"><thead><tr><th scope="col">Ziel</th><th scope="col">Zustand</th><th scope="col">Letzter Upload</th><th scope="col">Anzahl</th><th scope="col">Aktionen</th></tr></thead><tbody>';
    foreach ($targets as $t) {
        $label = CLOUD_CARD_TYPES[$t['type']] ?? ($t['type'] !== '' ? $t['type'] : '?');
        $res = $t['last'] === null ? ['sv-warn', 'noch keiner'] : ($t['rc'] === 0 ? ['sv-ok', 'ok'] : ($t['rc'] === 2 ? ['sv-bad', 'abgelehnt'] : ['sv-bad', 'Fehler']));
        $size = is_int($t['last']['size'] ?? null) && $t['last']['size'] > 0 ? ' · ' . e(sv_bytes((float)$t['last']['size'])) : '';
        $stale = $t['enabled'] && ($t['ok_time'] === 0 || $now - $t['ok_time'] > CLOUD_CARD_MAX_AGE);
        $h .= '<tr><td><b>' . e($t['name']) . '</b> · ' . e($label) . '<br><code class="small">' . e($t['remote'] . ':' . $t['dir']) . '</code>'
            . ($t['lock_days'] > 0 ? '<br><span class="muted small">Object Lock ' . $t['lock_days'] . ' Tage</span>' : '') . '</td>'
            . '<td class="' . ($t['enabled'] ? 'sv-ok' : 'muted') . '">' . ($t['enabled'] ? '● an' : '○ aus') . '</td>'
            . '<td><span class="' . $res[0] . '">' . $res[1] . '</span>' . ($t['time'] > 0 ? '<br><span class="muted small">' . bk_when($t['time']) . $size . '</span>' : '')
            . '<br><span class="small' . ($stale ? ' sv-warn' : ' muted') . '">Erfolg: ' . bk_when($t['ok_time']) . '</span>'
            . ($t['msg'] !== '' && $t['rc'] !== null && $t['rc'] !== 0 ? '<br><span class="sv-bad small">' . e($t['msg']) . '</span>' : '') . '</td>'
            . '<td>' . ($t['count'] !== null ? $t['count'] : '–') . ($t['keep'] !== null ? '<br><span class="muted small">behält ' . $t['keep'] . ' Tage</span>' : '') . ($t['total'] !== null ? '<br><span class="muted small">' . e(sv_bytes((float)$t['total'])) . '</span>' : '') . '</td><td>';
        if ($can) {
            $h .= '<form method="POST" class="bk-acts"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_do"><input type="hidden" name="target" value="' . e($t['name']) . '">'
                . bk_otp_field('cloud_test')
                . '<button class="btn btn-sm" name="do" value="cloud_test">Test</button>'
                . '<button class="btn btn-sm" name="do" value="cloud_upload"' . ($t['enabled'] ? '' : ' disabled title="Ziel ist aus"') . '>Jetzt hochladen</button>'
                . '<button class="btn btn-sm" name="do" value="cloud_list" title="Backups im Ziel auflisten und mit den lokalen vergleichen">Liste</button>'
                . ($t['enabled'] ? '<button class="btn btn-sm btn-danger" name="do" value="cloud_off" onclick="return confirm(' . e(json_encode('Cloud-Kopie „' . $t['name'] . '“ ausschalten? Die Backups liegen dann nur noch auf dem Server (vorhandene Kopien in der Cloud bleiben).', JSON_UNESCAPED_UNICODE)) . ')">Aus</button>'
                    : '<button class="btn btn-sm" name="do" value="cloud_on">An</button>')
                . '</form>';
        } else $h .= '<span class="muted small" title="' . e($why) . '">nur Ansicht</span>';
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table></div>';
    $h .= bk_cloud_details($targets, bk_archives($s), $can, $now);
    if (!empty($c) && empty($c['rclone']) && array_filter($targets, fn($t) => $t['enabled'])) $h .= '<p class="sv-warn small" role="alert">' . gn_ui('warnung') . ' rclone fehlt auf dem Server – <code>ghostnode update</code></p>';
    if (!$can) $h .= '<p class="muted small">' . e($why) . '.</p>';
    if ($can && sv_is_superuser()) $h .= '<details class="bk-ed"><summary class="sv-bad small">' . gn_img('loeschen', 22) . ' Alle Cloud-Zugänge löschen …</summary><form method="POST" class="bk-form">'
        . '<input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_cloud_wipe">'
        . '<p class="small">Schaltet alle Ziele aus und löscht alle gespeicherten Zugänge (rclone.conf) und die SSH-Schlüssel der Ziele. Backups in der Cloud bleiben. Danach den Zugriff auch beim Anbieter widerrufen. Nötig: Bestätigung oben (5 Minuten).</p>'
        . '<label class="bk-f">Zum Bestätigen LÖSCHEN eintippen<input name="confirm" autocomplete="off" required pattern="LÖSCHEN"></label>'
        . bk_otp_field('cloud_wipe') . '<button class="btn btn-sm btn-danger">Alle Zugänge löschen</button></form></details>';
    return $h . '<p class="muted small">Nur verschlüsselte Backups (.tar.age) verlassen den Server; Zugangsdaten (rclone.conf) bleiben nur root lesbar und werden hier nie gezeigt. '
        . 'Google Drive, OneDrive und Dropbox brauchen eine Anmeldung im Browser – nur im Terminal: <code>ghostnode cloud einrichten NAME</code></p></div>';
}

/** je Ziel: Storage-Box-Schlüssel (öffentlich), Vergleich mit den lokalen Archiven, Bearbeiten, Entfernen */
function bk_cloud_details(array $targets, array $arch, bool $can, int $now): string {
    $h = '';
    $local = array_column(array_filter($arch, fn($a) => $a['enc']), 'name');
    foreach ($targets as $t) {
        if ($t['name'] === '?') continue;
        $n = e($t['name']);
        $h .= '<details class="bk-ed"' . ($t['pubkey'] !== '' && $t['ok_time'] === 0 ? ' open' : '') . '><summary><b>' . $n . '</b> · Einzelheiten' . ($can ? ', bearbeiten, entfernen' : '') . '</summary>';
        if ($t['pubkey'] !== '') {   // Hetzner Storage Box / SFTP aus der Zentrale: nur der öffentliche Schlüssel
            $who = ($t['user'] !== '' ? e($t['user']) : 'uNNNNN') . '@' . ($t['host'] !== '' ? e($t['host']) : 'uNNNNN.your-storagebox.de');
            $h .= '<p class="small"><b>Öffentlicher SSH-Schlüssel dieses Ziels</b> (nur der öffentliche Teil – der private bleibt nur root lesbar auf dem Server):</p>'
                . '<textarea class="bk-key" readonly rows="3" aria-label="Öffentlicher SSH-Schlüssel von ' . $n . '">' . e($t['pubkey']) . '</textarea>'
                . '<ol class="bk-list bk-steps small"><li><b>Hetzner Console</b> → Storage Box' . ($t['user'] !== '' ? ' ' . e($t['user']) : '') . ' (bzw. Sub-account) → <b>SSH-Schlüssel</b> → Schlüssel oben einfügen. Bei Sub-accounts „SSH-Unterstützung“ einschalten.</li>'
                . '<li><i>oder</i> auf deinem PC per SFTP (mit dem Box-Kennwort, das hier nie eingegeben wird): <code>sftp -P ' . (int)($t['port'] ?? 23) . ' ' . $who . '</code>, dann <code>mkdir .ssh</code>, vorhandene <code>.ssh/authorized_keys</code> holen (<code>get</code>), die Zeile oben anhängen und wieder hochladen (<code>put authorized_keys .ssh/authorized_keys</code>) – vorhandene Schlüssel nicht überschreiben.</li>'
                . '<li>Dann hier <b>Test</b> drücken – klappt er, mit <b>An</b> einschalten.</li></ol>';
        }
        $h .= '<p class="small muted">Typ ' . e(CLOUD_CARD_TYPES[$t['type']] ?? ($t['type'] ?: '?')) . ($t['host'] !== '' ? ' · ' . e($t['host']) . ($t['port'] ? ':' . (int)$t['port'] : '') : '') . ($t['user'] !== '' ? ' · Benutzer ' . e($t['user']) : '')
            . ' · Bandbreite ' . e($t['bwlimit'] !== '' ? $t['bwlimit'] : 'unbegrenzt') . '</p>';
        $l = $t['listing'];
        if ($l) {
            $cloud = array_column($l['files'], 'name');
            $onlyC = array_values(array_diff($cloud, $local)); $onlyL = array_values(array_diff($local, $cloud));
            $h .= '<p class="small"><b>Liste vom ' . bk_when($l['time']) . ':</b> ' . count($cloud) . ' in der Cloud · ' . count(array_intersect($cloud, $local)) . ' auch lokal'
                . ' · <span class="' . ($onlyC ? 'sv-ok' : 'muted') . '">Nur in der Cloud: ' . count($onlyC) . '</span> · <span class="' . ($onlyL ? 'sv-warn' : 'muted') . '">Nur lokal: ' . count($onlyL) . '</span></p>';
            foreach (['Nur in der Cloud' => $onlyC, 'Nur lokal' => $onlyL] as $k => $list) if ($list)
                $h .= '<p class="small muted">' . $k . ': ' . implode(', ', array_map(fn($x) => '<code>' . e($x) . '</code>', array_slice($list, 0, 10))) . (count($list) > 10 ? ' …' : '') . '</p>';
            if ($onlyL) $h .= '<p class="small muted">„Nur lokal“ ist normal für Backups, die noch nicht hochgeladen oder in der Cloud schon aufgeräumt sind (die Cloud behält je Tag das letzte vollständige Backup für ' . ($t['keep'] ?? '?') . ' Tage und immer die 3 neuesten).' . '</p>';
        } else $h .= '<p class="small muted">Noch keine Liste – „Liste“ drücken, dann erscheint hier der Vergleich „Nur in der Cloud / Nur lokal“.</p>';
        if ($can) {
            $s3 = in_array($t['type'], ['s3', 'b2'], true);
            $h .= '<form method="POST" class="bk-form"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_cloud_edit"><input type="hidden" name="target" value="' . $n . '">'
                . '<div class="bk-fields"><label class="bk-f">Ordner' . ($s3 ? ' (bucket/ordner)' : '') . '<input name="dir" value="' . e($t['dir']) . '" required maxlength="200" pattern="[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}"></label>'
                . '<label class="bk-f">Behalten (Tage)<input name="keep" type="number" min="1" max="365" value="' . (int)($t['keep'] ?? 14) . '" required></label>'
                . '<label class="bk-f">Bandbreite (leer = unbegrenzt)<input name="bw" value="' . e($t['bwlimit']) . '" maxlength="30" placeholder="z. B. 10M"></label>'
                . ($s3 ? '<label class="bk-f">Object Lock (Tage, 0 = aus)<input name="lock" type="number" min="0" max="3650" value="' . (int)$t['lock_days'] . '"></label>' : '')
                . '</div>' . bk_otp_field('cloud_edit') . '<button class="btn btn-sm">Speichern</button></form>'
                . '<form method="POST" class="bk-form bk-danger"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_cloud_remove"><input type="hidden" name="target" value="' . $n . '">'
                . '<p class="small">Entfernen: das Ziel wird nicht mehr beschickt, die Backups in der Cloud bleiben (Einstellungen werden auf dem Server nur umbenannt). Nötig: Bestätigung oben (5 Minuten).</p>'
                . (sv_is_superuser() ? '<label class="small"><input type="checkbox" name="zugang" value="1"> auch den gespeicherten Zugang löschen' . ($t['pubkey'] !== '' ? ' (und den SSH-Schlüssel)' : '') . ' – nur, wenn kein anderes Ziel ihn nutzt</label>' : '<p class="muted small">Den gespeicherten Zugang löschen nur RootAdmins.</p>')
                . '<label class="bk-f">Name zum Bestätigen<input name="confirm" autocomplete="off" required placeholder="' . $n . '"></label>'
                . bk_otp_field('cloud_remove') . '<button class="btn btn-sm btn-danger">Ziel entfernen</button></form>';
        }
        $h .= '</details>';
    }
    return $h;
}

/** ＋ neues Ziel ohne Browser-Anmeldung (Storage Box/SFTP, S3-kompatibel) – Google Drive & Co. nur im Terminal */
function bk_cloud_add_card(array $s): string {
    [$can, $why] = bk_can_act();
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// ＋ Cloud-Ziel hinzufügen</span></div>';
    if (!$can) return $h . '<p class="muted small">' . e($why) . '.</p>' . bk_oauth_hint() . '</div>';
    if (!sv_is_superuser()) return $h . '<p class="muted small">Neue Ziele (neue Zugänge) legen nur RootAdmins an – auch mit Server-Code nicht. Im Terminal: <code>ghostnode cloud neu NAME --typ=sftp --host=… --benutzer=…</code> bzw. <code>--typ=s3 --endpoint=…</code> (fragt den S3-Zugang verdeckt ab).</p>' . bk_oauth_hint() . '</div>';
    $su = sv_stepup_ok(null, 'zugaenge');   // 🛡 Zugänge: Passwort + 2FA oder eigenes GhostVPN-Gerät (#115)
    if (!$su) $h .= '<p class="sv-warn small">▲ Neue Zugänge gehen nur aus einer Anmeldung mit 2FA.</p>';
    $common = fn(string $dirPh) => '<label class="bk-f">Name des Ziels<input name="name" required maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,31}" placeholder="z. B. storagebox"></label>'
        . '<label class="bk-f">Ordner<input name="dir" maxlength="200" placeholder="' . e($dirPh) . '" pattern="[A-Za-z0-9_][A-Za-z0-9_./-]{0,199}"></label>'
        . '<label class="bk-f">Behalten (Tage)<input name="keep" type="number" min="1" max="365" value="14"></label>'
        . '<label class="bk-f">Bandbreite (leer = unbegrenzt)<input name="bw" maxlength="30" placeholder="z. B. 10M"></label>';
    $h .= '<details class="bk-ed" open><summary><b>Hetzner Storage Box / SFTP</b></summary><form method="POST" class="bk-form"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_cloud_add"><input type="hidden" name="typ" value="sftp">'
        . '<div class="bk-fields">' . $common('ghostnode-backups')
        . '<label class="bk-f">Host<input name="host" required maxlength="253" placeholder="u123456.your-storagebox.de"></label>'
        . '<label class="bk-f">Benutzer<input name="user" required maxlength="64" placeholder="u123456"></label>'
        . '<label class="bk-f">Port<input name="port" type="number" min="1" max="65535" value="23"></label></div>'
        . bk_otp_field('cloud_add') . '<button class="btn btn-sm btn-gold"' . ($su ? '' : ' disabled title="Erst oben bestätigen"') . '>Ziel anlegen</button>'
        . '<p class="muted small">Der Server erzeugt für dieses Ziel einen eigenen SSH-Schlüssel (nur root) und merkt sich den Host-Schlüssel der Box. Ein Kennwort der Box wird hier nie eingegeben. Danach erscheint der öffentliche Schlüssel mit Anleitung bei „Cloud-Ziele“; das Ziel bleibt aus, bis der Test klappt.</p></form></details>';
    $pem = bk_seal_pub($s);
    $h .= '<details class="bk-ed"><summary><b>S3-kompatibel</b> (Hetzner Object Storage, Backblaze B2 S3, …)</summary>';
    if ($pem === '') $h .= '<p class="sv-warn small">▲ Der Server meldet noch keinen Schlüssel für verschlüsselte Zugänge – auf dem Server <code>ghostnode update</code> ausführen.</p>';
    else $h .= '<form method="POST" class="bk-form" autocomplete="off"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_cloud_add"><input type="hidden" name="typ" value="s3">'
        . '<div class="bk-fields">' . $common('bucket/ghostnode')
        . '<label class="bk-f">Endpoint (https)<input name="endpoint" required maxlength="260" placeholder="fsn1.your-objectstorage.com"></label>'
        . '<label class="bk-f">Region (optional)<input name="region" maxlength="40" placeholder="fsn1"></label>'
        . '<label class="bk-f">Object Lock (Tage, 0 = aus)<input name="lock" type="number" min="0" max="3650" value="0"></label>'
        . '<label class="bk-f">Access Key ID<input name="s3_key" required maxlength="128" autocomplete="off" spellcheck="false"></label>'
        . '<label class="bk-f">Secret Access Key<input name="s3_secret" type="password" required maxlength="128" autocomplete="new-password" spellcheck="false"></label></div>'
        . bk_otp_field('cloud_add') . '<button class="btn btn-sm btn-gold"' . ($su ? '' : ' disabled title="Erst oben bestätigen"') . '>Ziel anlegen</button>'
        . '<p class="muted small">Der Zugang wird in deinem Browser nicht gespeichert, von der Webseite nie gespeichert oder protokolliert und nur verschlüsselt an den Server übergeben (entschlüsseln kann nur root). Schlüssel nur für diesen Bucket anlegen; Object Lock beim Anlegen des Buckets einschalten. Der Server testet die Verbindung und schaltet das Ziel bei Erfolg ein.</p></form>';
    return $h . '</details>' . bk_oauth_hint() . '</div>';
}
function bk_oauth_hint(): string {
    return '<p class="muted small">Google Drive, OneDrive, Dropbox: Anmeldung im Browser (OAuth) – geht nur im Terminal des Servers: <code>ghostnode cloud einrichten NAME</code> (Anleitung erscheint dort).</p>';
}

/** ⚙ Plan & Prüfung: Aufbewahrung, Uhrzeit, Prüfung des neuesten Archivs, Verschlüsselung, SQLite-Kopie der Webseite */
function bk_plan_card(array $s, array $pend): string {
    [$can, $why] = bk_can_act();
    $hm = bk_schedule($s); $keep = bk_keep_days($s); $v = bk_verify($s); $arch = bk_archives($s);
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Plan &amp; Prüfung</span><span class="muted small">täglich ' . bk_hm($hm) . ' · ' . (bk_local_newest($s) ? 'lokal nur das neueste' : $keep . ' Tage') . '</span></div>';
    $h .= '<div class="sv-k"><span>Archive nur in der Cloud</span><b>' . (bk_local_newest($s) ? '● an' : '○ aus') . '</b></div>'
        . '<p class="muted small">' . (bk_local_newest($s) ? 'Lokal bleibt das neueste Archiv; die Tage-Grenze gilt nur noch für Archive ohne nachgewiesene Kopie. In der Cloud zählt „Behalten“ je Ziel in Tagen (je Tag das letzte vollständige Backup). ' : '')
        . 'Umschalten im Terminal: <code>ghostnode backup einstellen --nur-cloud=' . (bk_local_newest($s) ? 'aus' : 'an') . '</code></p>';
    if ($can) $h .= '<form method="POST" class="bk-form"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_plan"><div class="bk-fields">'
        . '<label class="bk-f">Aufbewahrung (Tage, 3–365)<input name="tage" type="number" min="3" max="365" value="' . $keep . '" required></label>'
        . '<label class="bk-f">Uhrzeit (Serverzeit)<input name="zeit" type="time" value="' . bk_hm($hm) . '" required></label></div>'
        . (sv_is_superuser() ? '' : '<p class="muted small">Eine kürzere Aufbewahrung dürfen nur RootAdmins.</p>')
        . bk_otp_field('backup_plan') . '<button class="btn btn-sm" onclick="return confirm(' . e(json_encode('Plan speichern? Wird die Aufbewahrung kürzer, löscht der nächste Lauf ältere Archive auf dem Server.', JSON_UNESCAPED_UNICODE)) . ')">Plan speichern</button></form>';
    $h .= '<div class="sv-k" style="margin-top:10px"><span>Letzte Prüfung</span><b class="' . (!$v ? 'muted' : ($v['rc'] === 0 ? 'sv-ok' : ($v['rc'] === 2 ? 'sv-warn' : 'sv-bad'))) . '">'
        . ($v ? bk_when($v['time']) . ' · ' . ($v['rc'] === 0 ? 'ok' : ($v['rc'] === 2 ? '▲ Warnung' : 'Fehler')) : 'noch keine') . '</b></div>';
    if ($v) $h .= '<p class="small muted">' . e($v['file']) . ($v['msg'] !== '' ? ' – ' . e($v['msg']) : '') . (($arch[0]['name'] ?? '') !== '' && $v['file'] !== $arch[0]['name'] ? ' <span class="sv-warn">(nicht das neueste Archiv)</span>' : '') . '</p>';
    if ($can) $h .= '<div class="bk-row"><form method="POST"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="bk_do"><input type="hidden" name="do" value="verify">'
        . '<button class="btn btn-sm">Neuestes Archiv prüfen</button></form>' . (array_filter($pend, fn($p) => ($p['action'] ?? '') === 'backup_verify') ? '<span class="sv-warn small">wartet</span>' : '') . '</div>';
    elseif ($why !== '') $h .= '<p class="muted small">' . e($why) . '.</p>';
    $h .= '<p class="muted small">Geprüft wird ohne Entschlüsseln: echte Datei, Größe, age-Kopf (Empfänger + Prüfzeile), Vergleich mit dem vorigen Archiv. Ob sich ein Archiv wirklich entschlüsseln lässt, prüfst du nur auf deinem PC (Schlüssel nie auf dem Server).</p>';
    $rt = bk_restoretest($s);
    $h .= '<div class="sv-k"><span>Rückspiel-Test (monatlich)</span><b class="' . (!$rt ? 'muted' : ($rt['rc'] === 0 ? 'sv-ok' : ($rt['rc'] === 2 ? 'sv-warn' : 'sv-bad'))) . '">'
        . ($rt ? bk_when($rt['time']) . ' · ' . ($rt['rc'] === 0 ? 'ok' : ($rt['rc'] === 2 ? '▲ Warnung' : 'Fehler')) : 'noch keiner') . '</b></div>';
    if ($rt && $rt['msg'] !== '') $h .= '<p class="small muted">' . e($rt['msg']) . '</p>';
    if ($rh = bk_restoretest($s, true)) $h .= '<p class="small muted">Von Hand (' . bk_when($rh['time']) . '): ' . e($rh['msg']) . '</p>';
    $h .= '<p class="muted small">Das tägliche Backup spielt einmal im Monat seine Teile zur Probe ein (Wegwerf-Datenbank), bevor es verschlüsselt. Von Hand: <code>ghostnode backup test</code>. Nach jeder echten Rückspielung: <code>ghostnode backup nachloeschen</code>.</p>';
    $keys = array_values(array_filter((array)($s['backup']['recipient_keys'] ?? []), fn($k) => is_string($k) && preg_match('/^[A-Za-z0-9 +\/=…-]{6,60}$/u', $k)));
    $h .= '<div class="sv-k"><span>Verschlüsselung (age)</span><b class="' . ($keys || !empty($s['backup']['recipients']) ? 'sv-ok' : 'sv-bad') . '">' . ($keys ? count($keys) . ' öffentliche Schlüssel' : (!empty($s['backup']['recipients']) ? 'eingetragen' : 'kein Schlüssel')) . '</b></div>';
    if ($keys) $h .= '<p class="small muted">' . implode(' · ', array_map(fn($k) => '<code>' . e($k) . '</code>', $keys)) . '</p>';
    $h .= '<p class="muted small">Schlüssel ändern nur als root auf dem Server: öffentlichen Schlüssel (age1…) in <code>/etc/ghostnode/backup-recipients.txt</code> eintragen (server/SECURITY.md) – absichtlich nicht über die Webseite, damit niemand mit Webseiten-Zugang die Backups für sich lesbar machen kann.</p>';
    // 2026-12-08: statt des Spiegels in die alte MySQL (gibt es nicht mehr) enthält jedes Backup eine SQLite-Kopie der Webseite
    if (!empty($s['backup']['sqlite_copy'])) $h .= '<div class="sv-k"><span>SQLite-Kopie der Webseite</span><b>● in jedem Backup</b></div>'
        . '<p class="muted small">Im Archiv unter <code>datenbank-sqlite/webseite</code> (verschlüsselt, gleich lange aufbewahrt). Notfall-Start der Webseite daraus: server/ROOTSERVER.md → „SQLite-Kopie im Backup“.</p>';
    return $h . '</div>';
}

function bk_restore_card(): string {
    return '<div class="panel sz-s"><div class="panel-title"><span>// Zurückholen</span></div><ol class="bk-list bk-steps">'
        . '<li>Archiv holen: per SFTP aus <code>/var/backups/ghostnode</code> oder <code>ghostnode cloud liste NAME</code></li>'
        . '<li>Nur auf deinem eigenen PC entschlüsseln: <code>age -d -i schluessel.txt ghostnode-….tar.age &gt; backup.tar</code></li>'
        . '<li>Einspielen als root auf dem Server – vorher <code>ghostnode backup</code>.</li></ol>'
        . '<p class="muted small">Der private age-Schlüssel gehört nie auf den Server.</p></div>';
}

/** Webseiten-Backups (data/backups) – gleiche Formulare, Rechte und Bestätigungen wie bisher im Bereich „System“ */
function bk_web_card(array $web, ?array $me): string {
    $dl = can('backup.download'); $owner = !empty($me['role_is_system']);
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('backup', 22) . ' Webseiten-Backups</span><span class="muted small">data/backups · ' . count($web) . '</span></div>';
    // 🧱 fester Boden: Herunterladen und Wiederherstellen nur frisch mit Passwort + 2FA (inc/core/twofa.php)
    if (($dl || $owner) && $me && ($fw = twofa_floor_reason($me)) !== '') {
        $h .= '<p class="muted small">' . gn_ui('schloss') . ' ' . e($fw) . '</p>';   // 2026-12-19: nur Hinweis – keine erneute Abfrage
    }
    if (!$web) $h .= '<p class="muted small">Noch keine. Aufgabe „Automatisches Backup“ einschalten oder jetzt eines erstellen.</p>';
    foreach (array_slice($web, 0, 15) as $b) {
        $h .= '<div class="stor"><span>' . gn_ui('paket') . ' ' . e(date('d.m.Y H:i', (int)$b['time'])) . '</span><span class="mono small">' . e(sv_bytes((float)$b['size'])) . '</span><span class="tools">';
        if ($dl) $h .= '<a class="btn btn-sm" href="backup.php?auto=' . urlencode((string)$b['name']) . '" aria-label="Herunterladen" title="Herunterladen">⇩</a>'
            . '<form method="POST" onsubmit="return confirm(\'Backup löschen?\');"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_delete"><input type="hidden" name="name" value="' . e((string)$b['name']) . '"><button class="btn btn-sm btn-danger" aria-label="Löschen" title="Löschen">×</button></form>';
        if ($owner) $h .= '<form method="POST" onsubmit="var c=prompt(\'Datenbank und JSON-Daten auf den Stand vom ' . e(date('d.m.Y H:i', (int)$b['time'])) . ' zurücksetzen? Vorher wird automatisch ein Sicherheits-Backup angelegt. Zum Bestätigen WIEDERHERSTELLEN eintippen:\');if(c===null)return false;this.confirm.value=c;return true;">'
            . '<input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_restore"><input type="hidden" name="confirm" value=""><input type="hidden" name="parts[]" value="db"><input type="hidden" name="parts[]" value="json"><input type="hidden" name="name" value="' . e((string)$b['name']) . '"><button class="btn btn-sm" title="Wiederherstellen" aria-label="Wiederherstellen">↺</button></form>';
        $h .= '</span></div>';
    }
    if ($dl) $h .= '<div class="bk-row"><form method="POST"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_now"><button class="btn btn-sm">Jetzt Backup erstellen</button></form>'
        . '<a href="backup.php" class="btn btn-sm">⇩ Vollständiges Backup herunterladen</a></div>';
    if ($owner) $h .= '<details style="margin-top: 12px;"><summary class="small">↺ Backup-Datei hochladen und wiederherstellen</summary>'
        . '<form method="POST" enctype="multipart/form-data" style="margin-top: 8px;"><input type="hidden" name="tab" value="backup"><input type="hidden" name="action" value="backup_restore">'
        . '<input type="file" name="zip" accept=".zip" required aria-label="Backup-Datei (.zip)">'
        . '<div class="small" style="margin: 6px 0;"><label><input type="checkbox" name="parts[]" value="db" checked> Datenbank</label> <label><input type="checkbox" name="parts[]" value="json" checked> JSON-Daten</label> <label><input type="checkbox" name="parts[]" value="uploads"> Bilder</label></div>'
        . '<input type="text" name="confirm" placeholder="WIEDERHERSTELLEN eintippen" aria-label="Zum Bestätigen WIEDERHERSTELLEN eintippen" autocomplete="off" required> <button class="btn btn-sm btn-danger">↺ Wiederherstellen</button>'
        . '<p class="muted small">Vorher wird automatisch ein Sicherheits-Backup des aktuellen Stands angelegt. Nur Dateien aus GhostNode-Backups werden übernommen (Datenbanken werden auf Beschädigung geprüft).</p></form></details>';
    return $h . '<p class="muted small" style="margin-top: 10px;">Enthält Datenbank(en) und JSON-Daten, keine Bilder und keine Schlüssel (data/keys – bitte getrennt sichern). Ein vollständiges Backup mit Bildern gibt es über „Vollständiges Backup herunterladen“. Wie viele behalten werden, steht unter System → Aufgabenplaner.</p></div>';
}

function bk_jobs_card(array $res, array $pend): string {
    $res = array_values(array_filter($res, fn($r) => in_array((string)($r['action'] ?? ''), BK_JOB_ACTIONS, true)));
    $pend = array_values(array_filter($pend, fn($p) => in_array((string)($p['action'] ?? ''), BK_JOB_ACTIONS, true)));
    $out = can('system.manage');   // Ausgabe der Aufträge nur mit dem Recht „System“ (wie im Bereich Server)
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// Letzte Aufträge</span><span class="muted small">Backup &amp; Cloud</span></div>';
    if ($pend) $h .= '<p class="sv-warn small">Wartet: ' . e(implode(', ', array_map(fn($p) => (string)($p['action'] ?? '') . (($p['arg'] ?? '') !== '' ? ' ' . $p['arg'] : ''), $pend))) . '</p>';
    if (!$res) $h .= '<p class="muted small">Noch keine.</p>';
    foreach (array_slice($res, 0, 8) as $r) {
        $st = (string)($r['state'] ?? '');
        [$c, $sy] = $st === 'ok' ? ['sv-ok', '✔'] : ($st === 'läuft' ? ['sv-warn', '⏳'] : ['sv-bad', '✖']);
        $line = '<b class="' . $c . '">' . gn_sym((string)$sy) . ' ' . e($st) . '</b> ' . e((string)($r['action'] ?? '')) . (!empty($r['arg']) ? ' ' . e((string)$r['arg']) : '')
            . ' · ' . bk_when((int)($r['started'] ?? 0)) . ' · von ' . e((string)($r['by'] ?? '')) . (isset($r['finished']) ? ' · ' . max(0, (int)$r['finished'] - (int)($r['started'] ?? 0)) . ' s' : '');
        $h .= $out && !empty($r['out']) ? '<details' . ($st === 'läuft' ? ' open' : '') . '><summary>' . $line . '</summary><div class="sv-log">' . e((string)$r['out']) . '</div></details>' : '<p class="small">' . $line . '</p>';
    }
    return $h . '</div>';
}

/** Gemeinsames Aussehen der Seiten „💾 Backup“ und „🗄 Speicher“ */
function bk_css(): string {
    return '<style>.sv-ok{color:var(--accent-green,#51e57e)}.sv-bad{color:#ff5c5c}.sv-warn{color:var(--accent-gold)}'
        . '.sv-k{display:flex;justify-content:space-between;gap:8px;font-size:.85rem}.sv-k span{color:var(--text-muted)}'
        . '.sv-t{width:100%;border-collapse:collapse;font-size:.84rem}.sv-t td{padding:5px 4px;border-bottom:1px solid rgba(56,213,230,.12);vertical-align:top}'
        . '.bk-t th{text-align:left;color:var(--text-muted);font-size:.78rem;padding:4px}.sv-p-scroll{overflow-x:auto}'
        . '.sv-log{font-family:monospace;font-size:.75rem;white-space:pre-wrap;max-height:240px;overflow:auto;background:rgba(0,0,0,.25);padding:8px;margin:6px 0 0}'
        . '.bk-kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:6px 24px}.bk-health{font-weight:700}'
        . '.bk-issues{margin:10px 0 0;padding-left:0;list-style:none;font-size:.85rem}.bk-issues li{margin:3px 0}'
        . '.bk-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}.bk-row form{display:inline-flex;gap:6px;align-items:center}'
        . '.bk-acts{display:flex;flex-wrap:wrap;gap:4px;align-items:center}.bk-list{margin:0;padding-left:0;list-style:none;font-size:.85rem}.bk-list li{margin:3px 0}'
        . '.bk-steps{list-style:decimal;padding-left:1.2em}.bk-t code,.bk-steps code,.bk-ed code{overflow-wrap:anywhere}'
        . '.bk-ed{margin-top:10px;border-top:1px solid rgba(56,213,230,.12);padding-top:8px}.bk-ed summary{cursor:pointer;min-height:28px}'
        . '.bk-form{margin-top:8px}.bk-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;margin-bottom:8px}'
        . '.bk-f{display:flex;flex-direction:column;gap:4px;font-size:.8rem;color:var(--text-muted)}.bk-f input{min-height:32px}'
        . '.bk-danger{border-top:1px dashed rgba(255,92,92,.35);padding-top:8px}.bk-key{width:100%;font-family:monospace;font-size:.75rem;word-break:break-all}'
        . '.bk-sec{font-size:1.1rem;margin:22px 0 10px}.bk-inline{display:inline-flex;gap:6px;align-items:center}'
        . '@media (pointer:coarse){.bk-f input,.bk-ed .btn,.bk-inline .btn{min-height:44px}}</style>';
}

/** Hinweis „Bestätigung für Server-Aufträge“ (Backup und Speicher) */
function bk_stepup_panel(?array $s, ?array $me): string {
    if ($s && can('system.manage') && (sv_strict() || sv_can_act())) {   // Zugänge anlegen/löschen brauchen die Bestätigung immer
        $su = sv_stepup_ok(null, 'zugaenge');   // 🛡 Cloud-Zugänge: Passwort + 2FA oder eigenes GhostVPN-Gerät (#115)
        return '<div class="panel"><div class="panel-title"><span>// Bestätigung für Server-Aufträge</span><span class="' . ($su ? 'sv-ok' : 'sv-warn') . '">' . ($su ? '● 2FA-Anmeldung' : '● gesperrt') . '</span></div>'
            . '<p class="muted small">' . (sv_strict() ? 'Cloud-Aufträge gehen nur aus einer Anmeldung mit 2FA' : 'Cloud-Zugänge anlegen, entfernen und löschen gehen nur aus einer Anmeldung mit 2FA') . (sv_is_superuser() ? '.' : ' und je Auftrag den Server-Code.') . '</p>'
            . ($su || !$me ? '' : '<p class="sv-k">' . sv_stepup_fields($me) . '</p>')   // 🔐 2026-12-19: nur Hinweis
            . '</div>';
    }
    return '';
}

function admin_bk_view(): void {
    zs_ctx('backup');
    require_once APP_ROOT . '/inc/core/backup.php';
    $s = sv_status(); $web = backup_list(); $now = time(); $me = current_user();
    echo bk_css();
    echo bk_stepup_panel($s, $me);
    $sys = can('system.manage');   // Server-, Cloud- und Auftragsdetails nur mit dem Recht „System“ (geringste Rechte)
    echo '<div class="gna-grid nx-masonry">' . bk_overview_card($s, $web, $now, !$sys);
    if (!$sys) {
        echo bk_web_card($web, $me)
            . '<div class="panel sz-m"><div class="panel-title"><span>// Server &amp; Cloud</span></div><p>Server-Backups, Cloud-Ziele und Aufträge sieht nur, wer das Recht „System“ (system.manage) hat.</p>'
            . '<p class="muted small">Hier siehst du die Backups der Webseite. Fragen zu Server-Backups bitte an die Administration.</p></div>';
    } elseif ($s) {
        $pend = sv_pending();
        echo bk_server_card($s, $pend) . bk_parts_card($s) . bk_cloud_card($s, $now) . bk_restore_card() . bk_cloud_add_card($s) . bk_plan_card($s, $pend) . bk_web_card($web, $me) . bk_jobs_card(sv_results(40), $pend)
            . sv_cloud_card($s['cloud'] ?? null, null, 'xl');   // frühere Server-Karte „☁ Cloud-Kopie der Backups“
    } else {
        echo bk_web_card($web, $me)
            . '<div class="panel sz-m"><div class="panel-title"><span>// Server-Backups</span></div><p>Server-Backups und die Cloud-Kopie gibt es auf dem <b>GhostNode-Root-Server</b> (täglich, verschlüsselt, Aufbewahrung einstellbar).</p>'
            . '<p class="muted small">Hier wurde kein Status des Server-Agents gefunden – auf Plesk oder einem normalen Webhosting gibt es ihn nicht. Dort bitte die Webseiten-Backups regelmäßig herunterladen.</p></div>';
    }
    echo '</div>' . zs_legacy_script();
    $running = $s && $sys && (array_filter(sv_results(12), fn($r) => ($r['state'] ?? '') === 'läuft' && in_array((string)($r['action'] ?? ''), BK_JOB_ACTIONS, true))
        || (sv_speicher_info($s)['job']['state'] ?? '') === 'läuft');   // 🗄 Umzug im Hintergrund
    if ($s && $sys && ($running || array_filter(sv_pending(), fn($p) => in_array((string)($p['action'] ?? ''), BK_JOB_ACTIONS, true)))) echo '<script>setTimeout(() => location.reload(), 15000);</script>';
}

/** 🗄 Speicher: Zusatzspeicher (Storage Box) – Zustand, Bereiche, Umzug aus einer Cloud; Recht system.manage wie bisher */
function admin_speicher_view(): void {
    zs_ctx('speicher');
    $s = sv_status(); $now = time(); $me = current_user();
    echo bk_css() . bk_stepup_panel($s, $me);
    if (!can('system.manage')) { echo '<div class="panel"><p class="muted">Der Zusatzspeicher ist nur mit dem Recht „System“ (system.manage) sichtbar.</p></div>'; return; }
    if (!$s) {
        echo '<div class="gna-grid nx-masonry"><div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('speicher', 22) . ' Zusatzspeicher</span></div><p>Den Zusatzspeicher gibt es auf dem <b>GhostNode-Root-Server</b> – hier wurde kein Status des Server-Agents gefunden (Plesk/Webhosting).</p></div></div>';
        return;
    }
    echo bk_speicher_section($s, $now) . zs_legacy_script();
    if ((sv_speicher_info($s)['job']['state'] ?? '') === 'läuft') echo '<script>setTimeout(() => location.reload(), 15000);</script>';
}

// ---------------------------------------------------------------- 💾 Backup-Wächter (Aufgabe „bkwatch“): Probleme ins Ereignis-Log
// Nutzt den vorhandenen Weg „Ereignis-Log → 📣 Logs → Discord“ (inc/core/logs.php) – kein eigener Versand. Jedes Problem wird einmal
// gemeldet (Stufe Fehler/Warnung, Bereich 💾 Backups), „wieder in Ordnung“ einmal, wenn alle Probleme weg sind. Zahlen im Text
// (Größen, Codes) zählen beim Vergleich nicht, damit z. B. „noch 3,1 GB frei“ nicht bei jedem Lauf neu gemeldet wird.
function bk_watch_key(array $item): string { return $item[0] . ':' . preg_replace('/[0-9][0-9.,:]*/', '#', $item[1]); }
function bk_watch(?array $s, array $web, int $now): string {
    require_once APP_ROOT . '/inc/core/logs.php';
    $items = bk_health($s, $web, $now)['items'];
    $prev = json_decode(setting('bk_watch_last', '[]'), true); $prev = is_array($prev) ? $prev : [];
    $keys = []; $new = 0;
    foreach ($items as $it) {
        $k = bk_watch_key($it); $keys[] = $k;
        if (in_array($k, $prev, true)) continue;
        log_event('backup', $it[0] === 'bad' ? 'Backup: Handlungsbedarf' : 'Backup: Warnung', ['actor' => 'System', 'level' => $it[0] === 'bad' ? 'error' : 'warn', 'result' => 'fehler', 'detail' => $it[1]]);
        $new++;
        bk_push($it[0] === 'bad' ? 'backup_fehler' : 'backup_warnung');
    }
    if (!$items && $prev) { log_event('backup', 'Backup: wieder in Ordnung', ['actor' => 'System', 'level' => 'info', 'detail' => $s ? 'Server-Backup aktuell, verschlüsselt, Cloud-Kopie ok.' : 'Webseiten-Backup aktuell.']); bk_push('backup_ok'); }
    set_setting('bk_watch_last', json_encode(array_values(array_unique($keys)), JSON_UNESCAPED_UNICODE));
    return $items ? count($items) . ' Hinweis(e), ' . $new . ' neu gemeldet' : 'alles in Ordnung';
}
/** GhostPush (neutral, nie der Text des Hinweises) */
function bk_push(string $art): void {
    try { require_once APP_ROOT . '/inc/modules/ghostpush.php'; gpush_melden($art); } catch (Throwable $e) { /* optional */ }
}
/** für den Aufgabenplaner: Status des Agents + Webseiten-Backups */
function bk_watch_task(): string {
    require_once APP_ROOT . '/inc/core/backup.php';
    return bk_watch(sv_status(), backup_list(), time());
}
