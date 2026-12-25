<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale 9.6 – erweiterte Protokolle (inc/core/logs.php) unter „System & Sicherheit“:
 *   📋 Ereignis-Log (audit.view)  – Betrieb, Dienste, Sicherheit, Fehler; Filter nach Bereich, Stufe, Ergebnis, Person, Zeitraum
 *   🧾 Audit-Log (audit.view)     – wer hat was in der Verwaltung getan; nur anhängen, Prüfung der Prüfsummen-Kette
 *   📣 Logs → Discord (system.manage) – je Strom und Bereich: Kanal, an/aus, Mindest-Stufe, sofort oder gesammelt; 18+-Kanal
 * Das bisherige „📜 Protokoll“ (audit_log) bleibt unverändert daneben bestehen.
 */
require_once __DIR__ . '/../core/logs.php';

const LOGS_ADMIN_TABS = ['events' => ['📋', 'Ereignis-Log', 'audit.view'], 'adminaudit' => ['🧾', 'Audit-Log', 'audit.view'], 'logsend' => ['📣', 'Logs → Discord', 'system.manage']];
const LOGS_ADMIN_ACTIONS = ['log_discord_save' => 'system.manage', 'log_send_now' => 'system.manage'];

function admin_logs_post(string $act, array $in): string {
    $me = current_user();
    if ($act === 'log_discord_save') { log_discord_save($in, $me); return 'Einstellungen gespeichert.'; }
    if ($act === 'log_send_now') { try { return 'Versand: ' . log_send_due(); } catch (Throwable $e) { throw new InvalidArgumentException($e->getMessage()); } }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_logs_view(string $tab): void {
    if ($tab === 'logsend') { admin_logs_send_view(); return; }
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $stream = $tab === 'adminaudit' ? 'audit' : 'event';
    $f = array_map(fn($v) => mb_substr(trim((string)$v), 0, 60), array_intersect_key($_GET, array_flip(['q', 'area', 'level', 'result', 'actor', 'from', 'to', 'page'])));
    $own = [];
    if (setting('gwf_schema', '0') !== '0' && ($me = current_user())) { require_once __DIR__ . '/../modules/gwfmod.php'; $own = gwf_own_report_ids($me); }
    $r = log_query($stream, $f + ['hide_reports' => $own]);
    $nsfwOk = can('nsfw.view');
    echo '<style>.lg-f{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:0 0 12px}.lg-f label{display:flex;flex-direction:column;gap:4px;font-size:.8rem;color:var(--text-muted)}'
        . '.lg-f input,.lg-f select,.lg-f .btn{min-height:36px}.lg-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.lg-tbl th,.lg-tbl td{text-align:left;padding:7px 6px;border-bottom:1px solid var(--border-color);vertical-align:top}'
        . '.lg-tbl td.d{overflow-wrap:anywhere;max-width:420px}.lg-l{font-size:.75rem;padding:1px 7px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}.lg-l.warn{color:var(--accent-gold)}.lg-l.error{color:var(--accent-red)}.lg-l.info{color:var(--accent-cyan)}'
        . '@media (pointer:coarse){.lg-f input,.lg-f select,.lg-f .btn{min-height:44px}}</style>';
    echo '<div class="grid"><div class="panel sz-xl"><div class="panel-title"><span>// ' . ($stream === 'audit' ? 'Audit-Log – Verwaltung (nur anhängen)' : 'Ereignis-Log – Betrieb, Dienste, Sicherheit') . ' · ' . (int)$r['total'] . ' Einträge</span></div>';
    if ($stream === 'audit') {
        $v = log_audit_verify();
        echo '<p class="small" role="status">' . ($v['ok'] ? 'Prüfsummen-Kette vollständig (' . (int)$v['rows'] . ' Einträge) – nichts wurde nachträglich geändert oder gelöscht' . ($v['red'] ? ', außer ' . (int)$v['red'] . ' Einträgen, in denen Namen gelöschter Konten belegt durch ein Pseudonym ersetzt sind' : '') . '.' : 'Prüfsummen-Kette unterbrochen bei Eintrag #' . (int)$v['bad'] . ' – das Audit-Log wurde außerhalb der Webseite verändert.') . '</p>';
    }
    echo '<form method="GET" action="admin.php" class="lg-f"><input type="hidden" name="tab" value="' . $h($tab) . '">'
        . '<label>Suche<input type="search" name="q" value="' . $h($f['q'] ?? '') . '"></label><label>Bereich<select name="area"><option value="">alle</option>';
    foreach (LOG_AREAS as $k => [$ic, $l]) echo '<option value="' . $k . '"' . (($f['area'] ?? '') === $k ? ' selected' : '') . '>' . $ic . ' ' . $h($l) . '</option>';
    echo '</select></label><label>Stufe<select name="level"><option value="">alle</option>';
    foreach (LOG_LEVEL_NAMES as $k => $l) echo '<option value="' . $k . '"' . (($f['level'] ?? '') === $k ? ' selected' : '') . '>' . $h($l) . '</option>';
    echo '</select></label><label>Ergebnis<select name="result"><option value="">alle</option>';
    foreach (LOG_RESULTS as $k) echo '<option value="' . $k . '"' . (($f['result'] ?? '') === $k ? ' selected' : '') . '>' . $h($k) . '</option>';
    echo '</select></label><label>Wer<input type="text" name="actor" value="' . $h($f['actor'] ?? '') . '" size="12"></label>'
        . '<label>Von<input type="date" name="from" value="' . $h($f['from'] ?? '') . '"></label><label>Bis<input type="date" name="to" value="' . $h($f['to'] ?? '') . '"></label><button class="btn">Filtern</button></form>';
    if (!$r['rows']) echo '<p class="muted">Keine Einträge.</p>';
    else {
        echo '<div style="overflow-x:auto"><table class="lg-tbl"><thead><tr><th>Zeit</th><th>Bereich</th><th>Aktion</th><th>Wer</th><th>Ziel</th><th>Ergebnis</th><th>Stufe</th><th>Einzelheiten</th></tr></thead><tbody>';
        foreach ($r['rows'] as $row) {
            $hide = !empty($row['nsfw']) && !$nsfwOk;
            echo '<tr><td>' . $h(date('d.m.Y H:i:s', (int)$row['ts'])) . '</td><td>' . $h((LOG_AREAS[$row['area']][0] ?? '') . ' ' . (LOG_AREAS[$row['area']][1] ?? $row['area'])) . '</td>'
                . '<td data-no-i18n>' . $h($hide ? '18+ ***' : gn_klar((string)$row['action'])) . '</td><td data-no-i18n>' . $h($row['actor']) . '</td><td data-no-i18n>' . $h($hide ? '' : $row['target']) . '</td><td>' . $h($row['result']) . '</td>'
                . '<td><span class="lg-l ' . $h($row['level']) . '">' . $h(LOG_LEVEL_NAMES[$row['level']] ?? $row['level']) . '</span></td><td class="d" data-no-i18n>' . $h($hide ? '' : $row['detail'])
                . ($stream === 'event' && ($row['ip_part'] ?? '') !== '' ? ' <small class="muted">' . $h($row['ip_part']) . '</small>' : '') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($r['pages'] > 1) {
            $base = $f; unset($base['page']);
            $qs = fn($p) => 'admin.php?' . http_build_query(['tab' => $tab] + $base + ['page' => $p], '', '&amp;');
            echo '<p class="small">' . ($r['page'] > 1 ? '<a class="btn btn-sm" href="' . $qs($r['page'] - 1) . '">‹ Neuere</a> ' : '')
                . 'Seite ' . (int)$r['page'] . ' von ' . (int)$r['pages'] . ($r['page'] < $r['pages'] ? ' <a class="btn btn-sm" href="' . $qs($r['page'] + 1) . '">Ältere ›</a>' : '') . '</p>';
        }
    }
    echo '<p class="muted small">Nie im Log: Passwörter, Schlüssel, Mail-Inhalte, volle IP-Adressen (nur gekürzt). Ältere Einträge vor 9.6 stehen weiter im „Protokoll“.'
        . ($stream === 'audit' ? ' Das Audit-Log wird nie gekürzt oder geändert.' : ' Das Ereignis-Log wird nach der Frist des Protokolls (Einstellung, mind. 30 Tage) aufgeräumt.') . '</p></div></div>';
}

function admin_logs_send_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $c = log_discord_conf();
    $st = log_outbox_stats();
    $lvl = function (string $name, string $sel) use ($h) { $o = '<select name="' . $name . '">'; foreach (LOG_LEVEL_NAMES as $k => $l) $o .= '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>ab ' . $h($l) . '</option>'; return $o . '</select>'; };
    $dig = function (string $name, int $sel) use ($h) { $o = '<select name="' . $name . '">'; foreach (LOG_DIGEST_STEPS as $k => $l) $o .= '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . $h($l) . '</option>'; return $o . '</select>'; };
    echo '<style>.ls-f label{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--text-muted)}.ls-f input,.ls-f select,.ls-f .btn{min-height:36px}.ls-row{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-bottom:10px}'
        . '.ls-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.ls-tbl td,.ls-tbl th{padding:6px;border-bottom:1px solid var(--border-color);text-align:left}.ls-tbl input[type=text]{width:190px}'
        . '@media (pointer:coarse){.ls-f input,.ls-f select,.ls-f .btn{min-height:44px}}</style>';
    echo '<form method="POST" action="admin.php?tab=logsend" class="ls-f"><input type="hidden" name="tab" value="logsend"><input type="hidden" name="action" value="log_discord_save"><div class="grid">';
    foreach (['audit' => ['Audit-Log', 'Verwaltung: Rechte, Rollen, Banne, Einstellungen, Freigaben'], 'event' => ['Ereignis-Log', 'Betrieb, Dienste, Sicherheit, Fehler – Standard für alle Bereiche']] as $s => [$t, $d]) {
        $x = $c['streams'][$s];
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . $h($t) . '</span></div><p class="muted small">' . $h($d) . '</p><div class="ls-row">'
            . '<label style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="streams[' . $s . '][on]" value="1"' . ($x['on'] ? ' checked' : '') . '> an</label>'
            . '<label>Kanal-ID<input type="text" name="streams[' . $s . '][channel]" value="' . $h($x['channel']) . '" inputmode="numeric" pattern="\d{15,22}"></label>'
            . '<label>Mindest-Stufe' . $lvl('streams[' . $s . '][min]', $x['min']) . '</label><label>Senden' . $dig('streams[' . $s . '][digest]', (int)$x['digest']) . '</label></div></div>';
    }
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Ereignis-Log je Bereich</span></div><p class="muted small">„wie Ereignis-Log“ = Einstellung oben; „eigene“ = eigener Kanal (leer = Kanal des Ereignis-Logs), eigene Stufe und Sammeln; „aus“ = dieser Bereich wird nie gesendet.</p>'
        . '<div style="overflow-x:auto"><table class="ls-tbl"><thead><tr><th>Bereich</th><th>Einstellung</th><th>Kanal-ID</th><th>Mindest-Stufe</th><th>Senden</th></tr></thead><tbody>';
    foreach (LOG_AREAS as $a => [$ic, $l]) {
        if ($a === 'nsfw') continue;
        $x = $c['areas'][$a] ?? null;
        $mode = $x === null ? 'inherit' : ($x['on'] ? 'own' : 'off');
        echo '<tr><td>' . gn_sym((string)$ic) . ' ' . $h($l) . '</td><td><select name="areas[' . $a . '][mode]" aria-label="Einstellung für ' . $h($l) . '">'
            . '<option value="inherit"' . ($mode === 'inherit' ? ' selected' : '') . '>wie Ereignis-Log</option><option value="own"' . ($mode === 'own' ? ' selected' : '') . '>eigene</option><option value="off"' . ($mode === 'off' ? ' selected' : '') . '>aus</option></select></td>'
            . '<td><input type="text" name="areas[' . $a . '][channel]" value="' . $h($x['channel'] ?? '') . '" inputmode="numeric" pattern="\d{15,22}" aria-label="Kanal-ID für ' . $h($l) . '"></td>'
            . '<td>' . $lvl('areas[' . $a . '][min]', (string)($x['min'] ?? 'info')) . '</td><td>' . $dig('areas[' . $a . '][digest]', (int)($x['digest'] ?? 0)) . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    $cur = (string)$c['nsfw_channel'];
    require_once APP_ROOT . '/inc/modules/age18acc.php';
    $may18 = adult_mod_ok(current_user());   // Ändern nur mit wirksamem 🔞 18+-Moderator (Besitzerin/RootAdmin/adult.moderate + eigenes Verified 18+); Leeren darf jede Person mit system.manage
    echo '<div class="panel sz-m"><div class="panel-title"><span>// 18+-Ereignisse</span></div>';
    if (!$may18) {
        echo '<label>18+-Kanal<select name="nsfw_channel"><option value="">— keiner (nie senden) —</option>' . ($cur !== '' ? '<option value="' . $h($cur) . '" selected>' . $h($cur) . '</option>' : '') . '</select></label>'
            . '<p class="muted small">Einen 18+-Kanal wählen geht nur mit dem Recht „18+-Moderator“ und eigenem Verified 18+. Abschalten („keiner“) geht immer.</p>';
    } elseif (($L = log_discord_channels())['ok']) {
        $opts = ''; $found = false;
        foreach ($L['channels'] as $ch) {
            if (!$ch['nsfw']) continue;
            if ($ch['id'] === $cur) $found = true;
            $opts .= '<option value="' . $h($ch['id']) . '"' . ($ch['id'] === $cur ? ' selected' : '') . '>#' . $h($ch['name']) . '</option>';
        }
        $stale = $cur !== '' && !$found;
        echo '<label>18+-Kanal<select name="nsfw_channel"><option value="">— keiner (nie senden) —</option>'
            . ($stale ? '<option value="' . $h($cur) . '" selected>' . $h($cur) . ' – nicht mehr als 18+ markiert / unbekannt</option>' : '') . $opts . '</select></label>';
        if ($stale) echo '<p class="small" style="color:#ff8a8a">' . gn_ui('warnung') . ' Der gespeicherte Kanal ist in Discord nicht (mehr) als 18+ markiert oder unbekannt. Bitte einen anderen wählen oder „keiner“.</p>';
    } else {
        echo '<label>18+-Kanal<select name="nsfw_channel"><option value="">— keiner (nie senden) —</option>' . ($cur !== '' ? '<option value="' . $h($cur) . '" selected>' . $h($cur) . '</option>' : '') . '</select></label>'
            . '<p class="muted small">Bot nicht erreichbar – Kanalliste kann nicht geladen werden. Einen anderen 18+-Kanal wählen geht erst wieder, wenn der Bot antwortet; Abschalten („keiner“) geht immer.</p>';
    }
    echo '<p class="muted small">Nur Kanäle, die in Discord als 18+ (altersbeschränkt) markiert sind. Ist der Kanal in Discord als 18+ markiert, kommen die Ereignisse im Klartext (persönliche Notizen und Begründungen nie), sonst nur als „***“. Bei Not-Aus wird nichts gesendet und Wartendes verworfen. „keiner“ = nie senden.</p></div>';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Warteschlange</span></div><p class="small">Offen: ' . (int)$st['open'] . ' · in Wiederholung: ' . (int)$st['retry'] . ' · aufgegeben (nach 3 Tagen): ' . (int)$st['failed'] . '</p>'
        . ($st['last_err'] !== '' ? '<p class="muted small" data-no-i18n>Letzter Fehler: ' . $h($st['last_err']) . '</p>' : '')
        . '<p class="muted small">Gesendet wird über den GhostNode-Bot (Aktion „log“, signiert). Ist er nicht erreichbar, wartet der Eintrag und wird später erneut gesendet.</p></div>';
    echo '<div class="panel sz-xl"><button class="btn btn-gold">Speichern</button></div></div></form>';
    echo '<form method="POST" action="admin.php?tab=logsend" style="margin-top:12px"><input type="hidden" name="tab" value="logsend"><input type="hidden" name="action" value="log_send_now"><button class="btn">Jetzt senden</button></form>';
}
