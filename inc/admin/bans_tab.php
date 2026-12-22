<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale 9.6 – „🚫 Banne“ unter „Benutzer & Rechte“ (Recht bans.manage): Person bannen (dauerhaft) oder zeitlich sperren,
 * Konten verknüpfen (Webseite, Zweitkonten = Umgehung, Discord, VRChat/Nexus), ändern, aufheben, Einsprüche entscheiden,
 * Mastodon-Löschfrist einstellen. Logik und Schutz (Besitzerin, man selbst, Admins nur durch Admins): inc/modules/bans.php.
 */
require_once __DIR__ . '/../modules/bans.php';

const BANS_ADMIN_TABS = ['bans' => ['🚫', 'Banne', 'bans.manage']];
const BANS_ADMIN_ACTIONS = ['ban_create' => 'bans.manage', 'ban_update' => 'bans.manage', 'ban_lift' => 'bans.manage', 'ban_link_add' => 'bans.manage',
                            'ban_link_remove' => 'bans.manage', 'ban_appeal' => 'bans.manage', 'ban_settings' => 'bans.manage', 'ban_job_retry' => 'bans.manage'];

function admin_bans_post(string $act, array $in): string {
    $me = current_user();
    $id = (int)($in['ban'] ?? 0);
    try {
        switch ($act) {
            case 'ban_create': $id = ban_create($me, $in); $_POST['back_q'] = 'ban=' . $id; return 'Bann #' . $id . ' gesetzt.';
            case 'ban_update': return ban_update($me, $id, $in);
            case 'ban_lift': return ban_lift($me, $id, (string)($in['why'] ?? ''));
            case 'ban_link_add': return ban_link_add($me, $id, (string)($in['kind'] ?? ''), (string)($in['value'] ?? ''));
            case 'ban_link_remove': return ban_link_remove($me, $id, (int)($in['link'] ?? 0));
            case 'ban_appeal': return ban_appeal_decide($me, $id, ($in['decision'] ?? '') === 'accept', (string)($in['answer'] ?? ''));
            case 'ban_settings': return ban_set_mstdn_days($me, (int)($in['days'] ?? 30));
            case 'ban_job_retry': return ban_job_retry($me, (int)($in['job'] ?? 0));
        }
    } catch (BanError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_bans_link_label(array $l): string {
    if (in_array($l['kind'], ['user', 'alt'], true)) { $u = user_load((int)$l['value']); return ($u ? '@' . $u['username'] : 'gelöschtes Konto') . ' #' . (int)$l['value']; }
    return (string)$l['value'];
}

function admin_bans_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $form = function (string $act, int $ban = 0, string $cls = 'bn-f') use ($h) {
        return '<form method="POST" action="admin.php?tab=bans' . ($ban ? '&ban=' . $ban : '') . '" class="' . $cls . '"><input type="hidden" name="tab" value="bans"><input type="hidden" name="action" value="' . $h($act) . '">'
            . ($ban ? '<input type="hidden" name="ban" value="' . $ban . '"><input type="hidden" name="back_q" value="ban=' . $ban . '">' : '');
    };
    $dt = fn($t) => $t ? date('d.m.Y H:i', (int)$t) : '–';
    $catSelect = function (string $sel = 'other') use ($h) {
        $o = '<optgroup label="Null-Toleranz (immer dauerhaft)">';
        foreach (BAN_ZERO_TOLERANCE as $k => $v) $o .= '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . $h($v) . '</option>';
        $o .= '</optgroup><optgroup label="Weitere Gründe">';
        foreach (array_diff_key(BAN_CATEGORIES, BAN_ZERO_TOLERANCE) as $k => $v) $o .= '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . $h($v) . '</option>';
        return $o . '</optgroup>';
    };
    $presets = function (bool $empty = false) use ($h) {
        $o = $empty ? '<option value="">– Dauer unverändert –</option>' : '';
        foreach (BAN_PRESETS as $k => [, $l]) $o .= '<option value="' . $k . '"' . (!$empty && $k === '24h' ? ' selected' : '') . '>' . $h($l) . '</option>';
        return $o . '<option value="">Eigenes Ende (Datum unten)</option>';
    };
    $days = ban_mstdn_days();
    echo '<style>.bn-f{display:flex;flex-direction:column;gap:10px;margin:0}.bn-f label{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--text-muted)}'
        . '.bn-f input,.bn-f select,.bn-f textarea{min-height:36px;box-sizing:border-box;width:100%}.bn-f textarea{min-height:64px}.bn-row{display:flex;flex-wrap:wrap;gap:10px}.bn-row>*{flex:1 1 160px}'
        . '.bn-inline{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:0}.bn-inline input,.bn-inline select{min-height:36px}.bn-inline .btn,.bn-f .btn{min-height:36px}'
        . '.bn-tbl{width:100%;border-collapse:collapse;font-size:.88rem}.bn-tbl th,.bn-tbl td{text-align:left;padding:8px 6px;border-bottom:1px solid var(--border-color);vertical-align:top}'
        . '.bn-tag{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}.bn-tag.perm{color:var(--accent-red)}.bn-tag.temp{color:var(--accent-gold)}.bn-tag.off{color:var(--text-muted)}'
        . '.bn-tabs{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px}.bn-tabs a{min-height:32px;display:inline-flex;align-items:center}.bn-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;font-size:.9rem}.bn-dl dt{color:var(--text-muted)}.bn-dl dd{margin:0;overflow-wrap:anywhere}'
        . '.bn-log{font-size:.85rem;max-height:360px;overflow:auto}.bn-log li{margin-bottom:4px}.bn-log li.bn-manual{border-left:3px solid var(--accent-gold);padding:4px 8px;background:rgba(240,180,41,.08)}'
        . '@media (pointer:coarse){.bn-f input,.bn-f select,.bn-f .btn,.bn-inline .btn,.bn-inline input,.bn-inline select,.bn-tabs a{min-height:44px}}</style>';
    echo '<div class="grid">';
    $sel = (int)($_GET['ban'] ?? 0);
    if ($sel && ($b = ban_get($sel))) admin_bans_detail($b, $form, $dt, $catSelect, $presets, $h);

    // Neuer Bann
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Person bannen oder sperren</span></div>' . $form('ban_create')
        . '<div class="bn-row"><label>GhostID<input type="text" name="who" placeholder="Benutzername oder #Nummer" autocomplete="off"></label>'
        . '<label>Bezeichnung (intern)<input type="text" name="label" maxlength="80" placeholder="z. B. Discord-Name"></label></div>'
        . '<div class="bn-row"><label>Discord-ID (optional)<input type="text" name="discord" inputmode="numeric" pattern="\d{15,22}" placeholder="vom Konto automatisch"></label>'
        . '<label>VRChat-/Nexus-ID (optional)<input type="text" name="vrc" placeholder="usr_…"></label></div>'
        . '<label>Zweitkonten (Webseite, Umgehung → dauerhaft)<input type="text" name="alts" placeholder="Namen oder #Nummern, durch Komma getrennt"></label>'
        . '<div class="bn-row"><label>Art<select name="kind"><option value="perm">Dauerhafter Bann</option><option value="temp">Zeitliche Sperre</option></select></label>'
        . '<label>Dauer (nur Sperre)<select name="preset">' . $presets() . '</select></label><label>Eigenes Ende<input type="datetime-local" name="until"></label></div>'
        . '<label>Grund-Art<select name="category">' . $catSelect() . '</select></label>'
        . '<label>Grund (sieht die Person)<textarea name="reason" minlength="5" maxlength="500" required></textarea></label>'
        . '<label>Interne Notiz / Beweise (sieht nur das Team, bleibt nach dem Aufheben)<textarea name="note" maxlength="4000"></textarea></label>'
        . '<p class="muted small" style="margin:0">Wirkung: Webseite gesperrt und abgemeldet, „Mit GhostID anmelden“ widerrufen, API-Schlüssel blockiert (nicht gelöscht), Voice, Mail und Panel gesperrt, '
        . 'Nexus gesperrt, Discord-Bann über den Bot, Mastodon gesperrt. <b>Mastodon:</b> bei dauerhaftem Bann werden die Mastodon-Daten nach '
        . ($days ? $days . ' Tagen' : '— (automatisches Löschen aus)') . ' gelöscht; wird der Bann vorher aufgehoben, geht nichts verloren – danach ist eine Wiederherstellung in Mastodon nicht mehr möglich '
        . '(die Daten der Webseite bleiben). Zeitliche Sperren löschen in Mastodon nie etwas.</p>'
        . '<button class="btn btn-danger">Bannen / sperren</button></form></div>';

    // Einstellungen + Stand
    $db = site_db();
    $cnt = fn($sql) => (int)$db->query($sql)->fetchColumn();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Stand & Einstellungen</span></div>'
        . '<dl class="bn-dl"><dt>Aktiv</dt><dd>' . $cnt("SELECT COUNT(*) FROM bans WHERE state = 'active' AND kind = 'perm'") . ' Banne · ' . $cnt("SELECT COUNT(*) FROM bans WHERE state = 'active' AND kind = 'temp'") . ' Sperren</dd>'
        . '<dt>Einsprüche</dt><dd>' . $cnt("SELECT COUNT(*) FROM bans WHERE appeal_state = 'open'") . ' offen</dd>'
        . '<dt>Aufträge</dt><dd>' . (($mn = $cnt('SELECT COUNT(*) FROM ban_jobs WHERE done = ' . BAN_JOB_MANUAL)) ? '<b>' . gn_ui('warnung') . ' ' . $mn . ' manuell nötig</b> · ' : '') . 'Discord ' . $cnt("SELECT COUNT(*) FROM ban_jobs WHERE done = 0 AND target = 'discord'") . ' · Mastodon ' . $cnt("SELECT COUNT(*) FROM ban_jobs WHERE done = 0 AND target = 'mastodon'") . '</dd></dl>'
        . $form('ban_settings', 0, 'bn-inline') . '<label class="muted small" style="display:flex;flex-direction:column;gap:4px">Mastodon-Daten löschen nach (Tage, 0 = nie)<input type="number" name="days" min="0" max="3650" value="' . $days . '" style="width:120px"></label><button class="btn">Speichern</button></form>'
        . '<p class="muted small">Gilt nur für dauerhafte Banne, ab dem Zeitpunkt, an dem ein Bann dauerhaft wurde. Mastodons eigener Löschauftrag wird beim Sperren entfernt; '
        . 'das Löschdatum geht mit der Sperre an Mastodon, gelöscht wird dort automatisch, sobald es erreicht ist. Eine geänderte Frist gilt sofort für alle aktiven Banne. Änderungen stehen im Audit-Log.</p></div>';

    // Liste
    $state = in_array($_GET['state'] ?? '', ['active', 'appeals', 'lifted', 'expired', 'all'], true) ? (string)$_GET['state'] : 'active';
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Übersicht</span></div><div class="bn-tabs">';
    foreach (['active' => 'Aktiv', 'appeals' => 'Einsprüche', 'lifted' => 'Aufgehoben', 'expired' => 'Abgelaufen', 'all' => 'Alle'] as $k => $l)
        echo '<a class="btn btn-sm' . ($k === $state ? ' btn-gold' : '') . '" href="admin.php?tab=bans&state=' . $k . '"' . ($k === $state ? ' aria-current="page"' : '') . '>' . $h($l) . '</a>';
    echo '<form method="GET" action="admin.php" class="bn-inline" style="margin-left:auto"><input type="hidden" name="tab" value="bans"><input type="hidden" name="state" value="' . $h($state) . '">'
        . '<input type="search" name="q" value="' . $h($q) . '" placeholder="Name, #Konto, Discord-/VRChat-ID" aria-label="Banne durchsuchen"><button class="btn btn-sm">Suchen</button></form></div>';
    $list = ban_list($state === 'all' ? '' : $state, $q);
    if (!$list) echo '<p class="muted">Keine Einträge.</p>';
    else {
        echo '<div style="overflow-x:auto"><table class="bn-tbl"><thead><tr><th>#</th><th>Person</th><th>Art</th><th>Grund</th><th>Seit</th><th>Stand</th><th></th></tr></thead><tbody>';
        foreach ($list as $b) {
            $tag = $b['state'] !== 'active' ? '<span class="bn-tag off">' . ($b['state'] === 'expired' ? 'abgelaufen' : 'aufgehoben') . '</span>'
                : ($b['kind'] === 'perm' ? '<span class="bn-tag perm">dauerhaft</span>' : '<span class="bn-tag temp">bis ' . $h($dt($b['end_at'])) . '</span>');
            echo '<tr><td>' . (int)$b['id'] . '</td><td data-no-i18n>' . $h($b['label'] !== '' ? $b['label'] : '–') . '</td><td>' . $tag . '</td><td>' . $h(BAN_CATEGORIES[$b['category']] ?? '') . '</td><td>' . $h($dt($b['start_at'])) . '</td>'
                . '<td>' . ($b['appeal_state'] === 'open' ? '<span class="bn-tag temp">Einspruch offen</span>' : '') . '</td><td><a class="btn btn-sm" href="admin.php?tab=bans&ban=' . (int)$b['id'] . '">Öffnen</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div></div>';
}

function admin_bans_detail(array $b, callable $form, callable $dt, callable $catSelect, callable $presets, callable $h): void {
    $id = (int)$b['id'];
    $active = $b['state'] === 'active';
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Bann #' . $id . ' · <span data-no-i18n>' . $h($b['label']) . '</span></span><a class="btn btn-sm" href="admin.php?tab=bans">Schließen</a></div>';
    echo '<div class="grid">';
    echo '<div class="sz-m"><dl class="bn-dl"><dt>Art</dt><dd>' . ($b['kind'] === 'perm' ? 'Dauerhafter Bann' . ($b['perm_since'] ? ' (seit ' . $h($dt($b['perm_since'])) . ')' : '') : 'Zeitliche Sperre bis ' . $h($dt($b['end_at']))) . '</dd>'
        . '<dt>Stand</dt><dd>' . ($active ? 'aktiv' : $h(($b['state'] === 'expired' ? 'abgelaufen' : 'aufgehoben') . ' am ' . $dt($b['lifted_at']) . ' · ' . $b['lifted_name'] . ($b['lift_reason'] !== '' ? ' – ' . $b['lift_reason'] : ''))) . '</dd>'
        . '<dt>Grund-Art</dt><dd>' . $h(BAN_CATEGORIES[$b['category']] ?? '') . (isset(BAN_ZERO_TOLERANCE[$b['category']]) ? ' · Null-Toleranz' : '') . '</dd>'
        . '<dt>Grund</dt><dd data-no-i18n>' . $h($b['reason']) . '</dd><dt>Notiz</dt><dd data-no-i18n style="white-space:pre-wrap">' . $h($b['note'] !== '' ? $b['note'] : '–') . '</dd>'
        . '<dt>Gesetzt</dt><dd>' . $h($dt($b['created']) . ' von ' . $b['created_name']) . '</dd>';
    $mdel = ban_mstdn_delete_at($b);
    if ($active && $b['kind'] === 'perm') echo '<dt>Mastodon</dt><dd>' . ($mdel ? 'Daten werden am ' . $h($dt($mdel)) . ' gelöscht (vorher aufheben = nichts geht verloren)' : 'wird nicht automatisch gelöscht') . '</dd>';
    echo '</dl></div>';

    // Verknüpfungen
    echo '<div class="sz-m"><b>Verknüpfte Konten</b><table class="bn-tbl"><tbody>';
    foreach (ban_links($id) as $l) {
        echo '<tr><td>' . $h(BAN_LINK_KINDS[$l['kind']] ?? $l['kind']) . '</td><td data-no-i18n>' . $h(admin_bans_link_label($l)) . '</td><td>'
            . ($active ? $form('ban_link_remove', $id, 'bn-inline') . '<input type="hidden" name="link" value="' . (int)$l['id'] . '"><button class="btn btn-sm">Lösen</button></form>' : '') . '</td></tr>';
    }
    echo '</tbody></table>';
    if ($active) echo $form('ban_link_add', $id, 'bn-inline') . '<select name="kind" aria-label="Art der Verknüpfung"><option value="alt">Zweitkonto (Umgehung → dauerhaft)</option><option value="discord">Discord-ID</option><option value="vrc">VRChat-/Nexus-ID</option></select>'
        . '<input type="text" name="value" required placeholder="Name, #Nummer oder ID" aria-label="Konto oder ID"><button class="btn btn-sm">Verknüpfen</button></form>';
    echo '</div>';

    if ($b['appeal_state'] !== '') {
        echo '<div class="sz-xl"><b>Einspruch</b> <small class="muted">' . $h($dt($b['appeal_at'])) . ' · ' . $h(['open' => 'offen', 'accepted' => 'angenommen', 'denied' => 'abgelehnt'][$b['appeal_state']] ?? '') . '</small>'
            . '<p data-no-i18n style="white-space:pre-wrap;border-left:3px solid var(--accent-cyan);padding-left:10px">' . $h($b['appeal']) . '</p>';
        if ($b['appeal_state'] === 'open' && $active) echo $form('ban_appeal', $id, 'bn-inline') . '<input type="text" name="answer" required maxlength="1000" placeholder="Antwort (sieht die Person)" aria-label="Antwort" style="flex:1;min-width:220px">'
            . '<button class="btn" name="decision" value="accept">✓ Annehmen (Bann aufheben)</button><button class="btn" name="decision" value="deny">Ablehnen</button></form>';
        elseif ($b['appeal_answer'] !== '') echo '<p class="muted small" data-no-i18n>Antwort: ' . $h($b['appeal_answer']) . '</p>';
        echo '</div>';
    }

    if ($active) {
        echo '<div class="sz-m"><b>Ändern</b>' . $form('ban_update', $id)
            . '<label>Grund-Art<select name="category">' . $catSelect((string)$b['category']) . '</select></label>'
            . '<label>Grund (sieht die Person)<textarea name="reason" minlength="5" maxlength="500" required>' . $h($b['reason']) . '</textarea></label>'
            . '<label>Interne Notiz<textarea name="note" maxlength="4000">' . $h($b['note']) . '</textarea></label>';
        if ($b['kind'] === 'temp') echo '<div class="bn-row"><label>Neue Dauer ab jetzt<select name="preset">' . $presets(true) . '</select></label><label>Eigenes Ende<input type="datetime-local" name="until"></label></div>'
            . '<label style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="make_perm" value="1" style="width:auto;min-height:0"> Dauerhaft machen (Mastodon-Frist beginnt ab jetzt)</label>';
        echo '<button class="btn">Speichern</button></form></div>';
        echo '<div class="sz-m"><b>Aufheben</b>' . $form('ban_lift', $id) . '<label>Warum? (steht im Protokoll)<input type="text" name="why" required minlength="3" maxlength="300"></label>'
            . '<p class="muted small" style="margin:0">Stellt alles wieder her: Konto aktiv, Nexus frei, Discord-Entbannung, Mastodon entsperrt. Beweise (Protokoll, Notiz) bleiben; widerrufene Anmelde-Freigaben muss die Person neu erteilen.</p>'
            . '<button class="btn">Bann aufheben</button></form></div>';
    }

    $jobs = ban_jobs_open($id);
    echo '<div class="sz-m"><b>Offene Aufträge</b>' . (!$jobs ? '<p class="muted small">Keine.</p>' : '<ul class="bn-log">');
    foreach ($jobs as $j) echo '<li' . ((int)$j['done'] === BAN_JOB_MANUAL ? ' class="bn-manual" role="alert"' : '') . '>' . ((int)$j['done'] === BAN_JOB_MANUAL ? '<b>' . gn_ui('warnung') . ' Manuell nötig</b> · ' : '') . $h(ucfirst($j['target']) . ': ' . $j['action'] . ($j['target'] === 'mastodon' && $j['action'] === 'suspend' ? ' (Löschung: ' . ban_mstdn_delete_date((int)(json_decode((string)$j['payload'], true)['delete_at'] ?? 0)) . ')' : '') . ($j['tries'] ? ' · ' . $j['tries'] . ' Versuch(e)' : '') . ($j['err'] !== '' ? ' · ' . $j['err'] : ''))
        . ((int)$j['done'] === BAN_JOB_MANUAL ? $form('ban_job_retry', $id, 'bn-inline') . '<input type="hidden" name="job" value="' . (int)$j['id'] . '"><button class="btn btn-sm">Erneut versuchen</button></form>' : '') . '</li>';
    echo ($jobs ? '</ul>' : '') . '</div>';
    echo '<div class="sz-m"><b>Bann-Protokoll</b><ul class="bn-log">';
    foreach (ban_log_rows($id) as $r) echo '<li><small class="muted">' . $h($dt($r['ts'])) . '</small> <b>' . $h(gn_klar((string)$r['action'])) . '</b> · <span data-no-i18n>' . $h($r['actor']) . ($r['detail'] !== '' ? ' – ' . $r['detail'] : '') . '</span></li>';
    echo '</ul></div></div></div>';
}
