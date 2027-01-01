<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky (eigener Bluesky-Server, Root-Script „ghostnode sky“, server/module/90-sky.sh): die Webseite liest nur die öffentliche
 * Angaben-Datei sky.public (Adressen, keine Geheimnisse, keine Konten) – für Statusseite und Datenschutzerklärung.
 * Dazu der Abholschein der Zentrale (Konto anlegen): die E-Mail-Adresse liegt kurz in den Einstellungen, der Auftrag nennt nur das Ticket; das
 * Root-Script holt sie einmal ab (tools/ghostsky.php), dabei wird der Eintrag gelöscht. Wird eine Geräte-Freigabe dafür abgelehnt oder läuft sie
 * ab, ist er sofort weg. Sonst nicht abgeholte sind nach GSKY_MAIL_TTL unbrauchbar und werden alle 5 Minuten gelöscht (Aufgabe „ghostpush“ des
 * Aufgabenplaners), außerdem beim Öffnen der Zentrale und beim nächsten Anlegen. Ohne laufenden Aufgabenplaner nur bei den letzten beiden.
 */
const GSKY_PUBLIC_FILE = '/etc/ghostnode/sky.public';
const GSKY_MAIL_PREFIX = 'gsky_mail_';
const GSKY_MAIL_TTL = 1500;   // Sekunden – länger als ein Auftrag bzw. eine Geräte-Freigabe gültig ist (höchstens 900)

/** gleiche Form wie sky_mail_ok im Root-Script */
function gsky_mail_ok(string $mail): bool { return (bool)preg_match('/^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,24}$/D', $mail); }

function gsky_setting_drop(string $key): int {
    $st = site_db()->prepare('DELETE FROM settings WHERE key = ?'); $st->execute([$key]);
    $c = &setting_cache(); unset($c[$key]);
    return $st->rowCount();
}
/** Auftrag bzw. Freigabe-Anfrage „anlegen“ wird nie ausgeführt (abgelehnt, abgelaufen) → Adresse sofort weg */
function gsky_mail_drop_arg(string $action, string $arg): void {
    if ($action === 'ghostsky' && preg_match('/^anlegen [a-z0-9-]+ ([0-9a-f]{32})\b/', $arg, $m)) gsky_setting_drop(GSKY_MAIL_PREFIX . $m[1]);
}
/** abgelaufene oder unlesbare Abholscheine löschen → Anzahl */
function gsky_mail_purge(?int $now = null): int {
    $now = $now ?? time(); $n = 0;
    $st = site_db()->prepare('SELECT key, value FROM settings WHERE key LIKE ?'); $st->execute([GSKY_MAIL_PREFIX . '%']);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$k, $v]) {
        $j = json_decode((string)$v, true);
        if (!is_array($j) || (int)($j['e'] ?? 0) < $now) $n += gsky_setting_drop((string)$k);
    }
    return $n;
}
/** Adresse für den Auftrag ablegen → Ticket (32 Hex) */
function gsky_mail_put(string $name, string $mail): string {
    gsky_mail_purge();
    $t = bin2hex(random_bytes(16));
    set_setting(GSKY_MAIL_PREFIX . $t, (string)json_encode(['n' => $name, 'm' => $mail, 'e' => time() + GSKY_MAIL_TTL]));
    return $t;
}
/** einmal abholen: Eintrag weg, Adresse nur bei passendem Namen und solange gültig (sonst '') */
function gsky_mail_take(string $ticket, string $name): string {
    if (!preg_match('/^[0-9a-f]{32}$/D', $ticket)) return '';
    $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([GSKY_MAIL_PREFIX . $ticket]); $v = $st->fetchColumn(); $st->closeCursor();
    if ($v === false || gsky_setting_drop(GSKY_MAIL_PREFIX . $ticket) !== 1) return '';   // nur wer den Eintrag löscht, bekommt ihn
    $j = json_decode((string)$v, true);
    if (!is_array($j) || ($j['n'] ?? null) !== $name || (int)($j['e'] ?? 0) < time()) return '';
    $m = (string)($j['m'] ?? '');
    return gsky_mail_ok($m) ? $m : '';
}

/** [SKY_URL, SKY_APPVIEW, SKY_RELAY, SKY_PLC] oder null = nicht eingerichtet (SKY_RELAY darf leer sein oder mehrere mit Komma nennen) */
function gsky_conf(): ?array {
    $f = (string)(getenv('GN_SKY_PUBLIC') ?: GSKY_PUBLIC_FILE);
    if (!@is_file($f) || !@is_readable($f)) return null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) if (preg_match("/^(SKY_URL|SKY_APPVIEW|SKY_RELAY|SKY_PLC)='([^']*)'$/", $line, $m)) $c[$m[1]] = $m[2];
    $url = '~^https://[a-z0-9.-]+(:[0-9]{1,5})?$~';
    foreach (['SKY_URL', 'SKY_APPVIEW', 'SKY_PLC'] as $k) if (!preg_match($url, $c[$k] ?? '')) return null;
    foreach (array_filter(explode(',', $c['SKY_RELAY'] ?? '')) as $r) if (!preg_match($url, $r)) return null;
    return $c + ['SKY_RELAY' => ''];
}

/** „Stelle: Betreiber (Land)“ – bekannte Adressen mit Namen, andere nur mit ihrem Rechnernamen (Betreiber dann beim Team erfragen) */
function gsky_stelle(string $url): string {
    $h = (string)parse_url($url, PHP_URL_HOST);
    if (preg_match('/(^|\.)(bsky\.app|bsky\.network|bsky\.chat)$/', $h) || $h === 'plc.directory') return $h . ' – Bluesky Social, PBC (USA)';
    if (preg_match('/(^|\.)eurosky\.(network|tech|social)$/', $h)) return $h . ' – Eurosky, Stichting Modal (Niederlande)';
    return $h;
}

/** Zeile für die Datenschutzerklärung [Dienst, Daten, Zweck, Empfänger, Rechtsgrundlage, Speicherdauer] oder null */
function gsky_datenschutz(): ?array {
    $c = gsky_conf();
    if (!$c) return null;
    $wohin = ['App-Ansicht (AppView): ' . gsky_stelle($c['SKY_APPVIEW'])];
    foreach (array_filter(explode(',', $c['SKY_RELAY'])) as $r) $wohin[] = 'Verteilung (Relay): ' . gsky_stelle($r);
    $wohin[] = 'Namensverzeichnis (PLC): ' . gsky_stelle($c['SKY_PLC']);
    $wohin[] = 'Meldungen an die Moderation: ' . gsky_stelle('https://mod.bsky.app');
    $wohin[] = 'Direktnachrichten: Chat-Dienst von ' . gsky_stelle('https://api.bsky.chat');
    return ['GhostSky (eigener Bluesky-Server)',
        'Kontoname und Kennung, E-Mail-Adresse, Passwort nur als Prüfsumme, deine Beiträge, Bilder, Videos, Profil, Likes, Follows und Einstellungen, Direktnachrichten; auch das, was du nicht veröffentlichst: deine Abrufe (Zeitleiste, Profile, Suche) und Mitteilungen laufen über die App-Ansicht; bei der Anmeldung über die Anmeldeseite auch IP-Adresse und Browser-Kennung',
        'ein Konto im Bluesky-Netzwerk führen; Beiträge, Profil, Likes und Follows sind öffentlich und werden im ganzen Netzwerk verteilt',
        'eigener Server; außerdem ' . implode('; ', $wohin) . '; die App, die du benutzt, und jeder Server des Netzwerks, der öffentliche Beiträge abruft. Die App-Ansicht erhält auch deine nicht öffentliche Nutzung (Abrufe, Mitteilungen). Direktnachrichten laufen über den Chat-Dienst von Bluesky und bleiben nicht auf unserem Server. E-Mails über unseren Mailversand',
        'Art. 6 Abs. 1 lit. b DSGVO; Übermittlung in die USA, soweit du die Veröffentlichung und Nutzung im Bluesky-Netzwerk selbst willst: Art. 49 Abs. 1 lit. b DSGVO',
        'bis du Beiträge oder das Konto löschst; in Sicherungen des Servers bis zu deren Ablauf; Kopien bei anderen Stellen des Netzwerks können bestehen bleiben. Im Namensverzeichnis (PLC) bleiben der Verlauf deiner Handles und deine öffentlichen Schlüssel dauerhaft öffentlich, auch nach dem Löschen. Protokolle: Meldungen des Dienstes höchstens 3 Dateien zu je 10 MB (ältere werden überschrieben); kein Zugriffsprotokoll im Webserver, sein Fehlerprotokoll 14 Tage'];
}
