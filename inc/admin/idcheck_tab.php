<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 🥽 Nexus & Apps → „🪪 Ausweis-Prüfung“ – nur Besitzerin und RootAdmins (nx_age_is_owner: nie weitere Admins, „Ansicht
 * als Rolle“, Admin-App, Bot oder API; der Bereich ist für alle anderen unsichtbar, die Aktionen lehnen zusätzlich ab und protokollieren).
 * Liste offener Anfragen (Konto, Datum, Restzeit) · Ansehen erst nach frischem Step-up (Passwort + 2FA, 5 Minuten) über einen
 * Einmal-Link · ✅ bestätigen (bestehender manueller Weg, höchstens NX_MANUAL_MAX_DAYS = 183 Tage) / ❌ ablehnen mit Grund → Bild sofort gelöscht.
 * 🎥 Video-Hilfe (inc/modules/videocheck.php): Ergebnis-Karte mit Ampel und Klartext neben der Kopie, Einzelbilder als Übersichtsbild über
 * einen eigenen Einmal-Link (gleiche Regeln), „Jetzt auswerten“ – nur eine Hilfe, bestätigt wird weiter über den bestehenden Weg.
 * 🎥 Das Video ist PFLICHT (Besitzerin 2026-12-13): ohne Auswerte-Dienst ist der Ausweis-Weg geschlossen. „👁 Formular-Vorschau“ öffnet
 * alter18.php?vorschau=1 (nur Besitzerin/RootAdmin, Hochladen/Video-Senden aus, auch ohne verbundenes VRChat-Konto).
 * Logik: inc/modules/idcheck.php. Kein Inline-Skript: Rückfragen über form[data-confirm] (assets/js/roles.js), Passkey über webauthn.js.
 */
require_once __DIR__ . '/../modules/idcheck.php';
require_once __DIR__ . '/../modules/videocheck.php';

const IDC_ADMIN_TABS = ['idcheck' => ['🪪', 'Ausweis-Prüfung', 'admin.access']];
/** Aktionen → Recht für admin.php ($perm_for); dass es Besitzerin oder RootAdmin ist, prüft admin_idc_post / das Modul selbst */
const IDC_ADMIN_ACTIONS = ['idc_stepup' => 'admin.access', 'idc_approve' => 'admin.access', 'idc_reject' => 'admin.access', 'idc_vc_analyse' => 'admin.access'];

/** Bereich nur für Besitzerin und RootAdmins sichtbar */
function idc_tab_visible(?array $me = null): bool { return idc_is_owner($me ?? current_user()); }

function admin_idc_post(string $act, #[\SensitiveParameter] array $in): string {
    $me = current_user();
    try {
        switch ($act) {
            case 'idc_stepup':
                idc_need_owner($me, 'Bestätigung (Passwort + 2FA)', '', false);
                sv_stepup($me, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']));
                return 'Bestätigt – Ausweis-Kopien kannst du jetzt 5 Minuten lang ansehen und entscheiden.';
            case 'idc_approve': return idc_approve($me, (string)($in['rid'] ?? ''), $in);
            case 'idc_reject':  return idc_reject($me, (string)($in['rid'] ?? ''), $in);
            case 'idc_vc_analyse': return vc_analyse_now($me, (string)($in['rid'] ?? ''));
        }
    } catch (IdcError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function idc_h_form(string $act, string $inner, string $confirm = ''): string {
    return '<form method="POST"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '><input type="hidden" name="tab" value="idcheck"><input type="hidden" name="action" value="' . e($act) . '">' . $inner . '</form>';
}
function idc_h_left(int $created): string {
    $s = $created + IDC_KEEP_DAYS * 86400 - idc_now();
    return $s <= 0 ? 'jetzt' : ($s >= 86400 ? floor($s / 86400) . ' Tg. ' . floor(($s % 86400) / 3600) . ' Std.' : floor($s / 3600) . ' Std. ' . floor(($s % 3600) / 60) . ' Min.');
}
const IDC_STATUS = ['approved' => ['✅', 'bestätigt'], 'rejected' => ['❌', 'abgelehnt'], 'expired' => ['⌛', 'nach 7 Tagen gelöscht'], 'withdrawn' => ['↩', 'zurückgezogen'], 'deleted' => ['🗑', 'gelöscht'], 'open' => ['⏳', 'offen'], 'deciding' => ['⏳', 'in Bearbeitung']];

const IDC_CSS = '<style>.idc-grid .idc-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}.idc-grid .idc-img{display:block;max-width:100%;height:auto;border:1px solid var(--border-color);background:#000}'
    . '.idc-grid textarea{width:100%;box-sizing:border-box;min-height:64px}.idc-grid .idc-list a{display:inline-flex;min-height:28px;align-items:center}.idc-grid .tbl th,.idc-grid .tbl td{white-space:nowrap}.idc-grid .tbl-wrap{overflow-x:auto}'
    . '.idc-grid label.idc-chk{display:flex;gap:8px;align-items:flex-start;margin:8px 0;min-height:28px}.idc-grid label.idc-chk input{width:auto;min-height:0;margin-top:3px}'
    . '.idc-grid .vc-rows{list-style:none;margin:6px 0 10px;padding:0}.idc-grid .vc-rows li{display:flex;gap:10px;align-items:flex-start;padding:6px 0;border-bottom:1px solid var(--border-color)}'
    . '.idc-grid .vc-rows li:last-child{border-bottom:0}.idc-grid .vc-ic{flex:none;min-width:1.6em;text-align:center}.idc-grid .vc-gruen{color:var(--accent-green)}.idc-grid .vc-gelb{color:var(--accent-gold)}.idc-grid .vc-rot{color:var(--accent-red)}.idc-grid .vc-neutral{color:inherit}'
    . '.idc-grid .vc-head{font-size:1.05rem;font-weight:600;margin:4px 0 2px}.idc-grid .vc-note{border-left:3px solid var(--accent-gold);padding:4px 10px;margin:8px 0}</style>';

/** Ansicht des Bereichs */
function admin_idc_view(?array $me = null): void {
    $me = $me ?? current_user();
    echo IDC_CSS . '<div class="grid2 idc-grid">';
    if (!idc_is_owner($me)) {
        echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('ausweis', 22) . ' Ausweis-Prüfung</span></div><p>Nur die Besitzerin und RootAdmins prüfen Ausweis-Kopien – nie andere Admins, Bot, Admin-App oder API.</p></div></div>';
        return;
    }
    idc_task_maybe();   // Ablauf nach 7 Tagen auch, wenn der Aufgabenplaner ruht (gedrosselt)
    require_once __DIR__ . '/../modules/age18acc.php';
    $fa = sv_stepup_ok($me);
    $ok = $fa && adult_mod_ok($me);   // wie idc_need_owner(): RootAdmin nur mit eigenem gültigem Verified 18+ und ohne Not-Aus – sonst auch keine Video-Werte in der Ansicht
    $open = idc_open_list();
    $sel = (string)($_GET['idc'] ?? '');
    $panic = nx_panic_on();
    $vcOn = vc_available();

    if ($panic) echo '<div class="panel sz-xl" role="alert"><div class="panel-title"><span>// ' . gn_img('stopp', 22) . ' Not-Aus (Panik) ist an</span></div><p>Neue Anfragen sind gesperrt und es werden keine 18+-Freigaben vergeben. Ansehen und Ablehnen (= Löschen) geht weiter; offene Kopien werden trotzdem nach ' . IDC_KEEP_DAYS . ' Tagen gelöscht.</p></div>';

    // ---- offene Anfragen
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('countdown', 22) . ' Offene Anfragen</span><span class="muted small">' . count($open) . '</span></div>';
    if (!$open) echo '<p class="muted">✓ Nichts offen.</p>';
    else {
        echo '<div class="tbl-wrap"><table class="tbl idc-list"><thead><tr><th>Konto</th><th>Eingang</th><th>Löschung in</th><th>Abrufe</th><th>Video</th><th></th></tr></thead><tbody>';
        foreach ($open as $r) {
            $u = user_load((int)$r['user_id']);
            echo '<tr><td>' . e($u ? '@' . $u['username'] : 'Konto #' . (int)$r['user_id']) . '</td><td>' . e(date('d.m.Y H:i', (int)$r['created'])) . '</td><td>' . e(idc_h_left((int)$r['created'])) . '</td><td>' . (int)$r['views'] . '</td>'
                . '<td>' . idc_h_vc_badge(vc_for_request((int)$r['id']), $ok && idc_may_open($me, $r)) . '</td>'
                . '<td>' . ($ok ? '<a class="btn btn-sm" href="admin.php?tab=idcheck&amp;idc=' . e($r['rid']) . '#idc-view">' . (idc_may_open($me, $r) ? 'Ansehen' : 'nur Besitzerin') . '</a>' : '<span class="muted small">' . ($fa ? 'nur mit eigenem Verified 18+' : 'erst bestätigen') . '</span>') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="muted small">Ohne Entscheidung wird jede Kopie nach ' . IDC_KEEP_DAYS . ' Tagen automatisch gelöscht; die Person bekommt einen Hinweis.</p></div>';

    // ---- Bestätigung
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('sicherheit', 22) . ' Bestätigung</span><span class="muted small">Besitzerin und RootAdmins</span></div>';
    echo '<p class="small"><a class="btn btn-sm" href="alter18.php?vorschau=1">Formular-Vorschau</a> <span class="muted">so sieht alter18.php für Personen aus – Hochladen und Video-Senden sind dort abgeschaltet.</span></p>';
    if ($ok) echo '<p class="small">✓ Anmeldung mit 2FA – keine erneute Abfrage.</p>';
    elseif ($fa) echo '<p class="small" role="status">Ausweis-Kopien und Video-Ergebnisse siehst du als RootAdmin nur mit eigenem gültigem „Verified 18+“ und nicht während des Not-Aus.</p>';
    else echo '<p class="small">Ausweis-Kopien siehst du nur aus einer Anmeldung mit 2FA. Jeder Abruf steht im Protokoll.</p>'
        . idc_h_form('idc_stepup', '<div class="idc-row">' . sv_stepup_fields($me) . '</div>');
    echo '<p class="muted small">Sichtprüfung einer Ausweis-Kopie ist <b>kein</b> von der KJM bewertetes Altersverifikationssystem – sie ist deine persönliche Prüfung (Rückfall-Weg). '
        . 'Keine automatische Freigabe, keine Weitergabe. Freigabe höchstens ' . NX_MANUAL_MAX_DAYS . ' Tage.</p>';
    if ($vcOn) {
        $pg = vc_ping();
        echo $pg['ok'] ? '<p class="small">Video-Hilfe: bereit – wertet lokal auf diesem Server aus (ohne Netz)' . ($pg['ocr'] ? '' : ', <span class="red">Texterkennung liest nicht (Geburtsdatum bleibt „unsicher“)</span>') . '. Das Video ist Pflicht für den Ausweis-Weg – das Ergebnis bleibt nur eine Hilfe, kein Beweis.</p>'
            : '<p class="small red" role="alert">Video-Hilfe: Dienst antwortet nicht (' . e(VC_ERR[$pg['err']] ?? $pg['err']) . ') – auf dem Server: <code data-no-i18n>ghostnode videocheck test</code>.</p>';
    } else echo '<p class="small vc-note" role="alert">Video-Hilfe: <b>nicht verfügbar</b> – ' . e(vc_unavailable_reason()) . '. Weil das Video Pflicht ist, ist der <b>Ausweis-Weg geschlossen</b>: Personen sehen „' . e(IDC_CLOSED) . '“ und können nichts hochladen.</p>';
    echo '</div>';

    // ---- Ansicht einer Anfrage
    if ($ok && $sel !== '' && ($r = idc_row($sel)) && $r['status'] === 'open' && !idc_expired($r) && !idc_may_open($me, $r)) {
        echo '<div class="panel sz-xl" id="idc-view"><div class="panel-title"><span>// ' . gn_img('ausweis', 22) . ' Anfrage #' . e(substr($sel, 0, 8)) . '</span></div>'
            . '<p role="status">Diese Anfrage wurde unter der früheren Einwilligung („nur die Besitzerin“) gestellt. Kopie und Video öffnen und bestätigen kann nur die Besitzerin.</p></div>';
    } elseif ($ok && $sel !== '' && ($r = idc_row($sel)) && $r['status'] === 'open' && !idc_expired($r)) {
        $u = user_load((int)$r['user_id']);
        $acc = vrc_account((int)$r['user_id']);
        $vidNow = strtolower((string)($acc['vrc_id'] ?? ''));
        $n = '';
        $fileOk = idc_file_ok($r);
        if ($fileOk) { try { $n = idc_view_token($me, $sel); } catch (IdcError $e) { /* nicht offen */ } }
        $vrow = vc_for_request((int)$r['id']);
        $hasVc = $vrow && (string)$vrow['file'] !== '';
        echo '<div class="panel ' . ($hasVc ? 'sz-m' : 'sz-xl') . '" id="idc-view"><div class="panel-title"><span>// ' . gn_img('ausweis', 22) . ' Anfrage #' . e(substr($sel, 0, 8)) . '</span><span class="muted small">' . e($u ? '@' . $u['username'] : 'Konto #' . (int)$r['user_id']) . ' · ' . e(date('d.m.Y H:i', (int)$r['created'])) . '</span></div>'
            . '<p class="small">VRChat: <code data-no-i18n>' . e((string)$r['vrc_id']) . '</code>' . ($vidNow !== (string)$r['vrc_id'] ? ' <span class="red">' . gn_ui('warnung') . ' Verbindung hat sich geändert – bitte ablehnen</span>' : '') . ' · Abrufe bisher: ' . (int)$r['views'] . '</p>'
            . ($n !== '' ? '<img class="idc-img" src="admin.php?idc_img=' . e($sel) . '&amp;n=' . e($n) . '" alt="Ausweis-Kopie der Anfrage ' . e(substr($sel, 0, 8)) . ' (nur für die Prüfung)" referrerpolicy="no-referrer" decoding="async">'
                . '<p class="muted small">Der Bild-Link gilt einmal und ' . (IDC_VIEW_TTL / 60) . ' Minuten. Zum erneuten Ansehen die Seite neu laden. Nichts speichern, nichts weitergeben.</p>' : '')
            . (!$fileOk ? '<p class="red" role="alert">' . gn_ui('warnung') . ' ' . e(IDC_FILE_GONE) . '</p>' . idc_h_form('idc_reject', '<input type="hidden" name="rid" value="' . e($sel) . '"><input type="hidden" name="reason" value="Datei fehlt oder ist nicht lesbar – bitte neu hochladen">'
                . '<button class="btn btn-danger">Ablehnen (Datei fehlt)</button>', 'Anfrage ablehnen (Datei fehlt)?') : '')
            . '</div>';
        if ($hasVc) admin_idc_vc_card($me, $sel, $vrow);
        if (!$fileOk) { echo '</div>'; return; }
        $days = ''; foreach ([183, 90, 60, 30, 14, 7] as $d) $days .= '<option value="' . $d . '"' . ($d === NX_MANUAL_MAX_DAYS ? ' selected' : '') . '>' . $d . ' Tage</option>';
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('v-checkliste', 22) . ' 18+ bestätigen</span></div>'
            . idc_h_form('idc_approve', '<input type="hidden" name="rid" value="' . e($sel) . '">'
                . '<label class="idc-chk"><input type="checkbox" name="confirm" value="1" required> Ich habe das Geburtsdatum selbst geprüft: Die Person ist mindestens 18 Jahre alt, der Ausweis ist gültig, das Foto passt zum Konto (soweit erkennbar).</label>'
                . '<div class="idc-row"><label for="idc-days">Gültig</label><select id="idc-days" name="days">' . $days . '</select></div>'
                . '<p class="muted small">Eingetragen über den bestehenden manuellen Weg (Nachweis-Notiz „Nachweis per Upload geprüft am ' . e(date('d.m.Y', idc_now())) . '“, Protokoll, ggf. Geräte-Freigabe). Danach wird die Kopie sofort gelöscht.</p>'
                . '<button class="btn btn-gold"' . ($panic ? ' disabled' : '') . '>18+ bestätigen</button>', 'Verified 18+ für dieses Konto eintragen und die Kopie löschen?')
            . '</div>';
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('loeschen', 22) . ' Ablehnen</span></div>'
            . idc_h_form('idc_reject', '<input type="hidden" name="rid" value="' . e($sel) . '">'
                . '<label for="idc-why">Grund (die Person sieht ihn – keine Ausweisdaten hineinschreiben)</label><textarea id="idc-why" name="reason" maxlength="300" required placeholder="z. B. Geburtsdatum nicht lesbar / geschwärzt, Ausweis abgelaufen, keine Ausweis-Vorderseite"></textarea>'
                . '<button class="btn btn-danger">Ablehnen und löschen</button>', 'Ablehnen und die Kopie sofort löschen?')
            . '</div>';
    } elseif ($sel !== '' && $ok) echo '<div class="panel sz-xl"><p class="muted">Diese Anfrage ist nicht (mehr) offen.</p></div>';

    // ---- letzte Entscheidungen (nur Ergebnis-Daten)
    $rec = idc_recent(20);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('audit', 22) . ' Zuletzt entschieden</span><span class="muted small">gespeichert: Ergebnis, Methode, Datum, prüfende Person, Ablauf</span></div>';
    if (!$rec) echo '<p class="muted">Noch nichts.</p>';
    else {
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Ergebnis</th><th>Datum</th><th>Von</th><th>Gültig bis / Grund</th></tr></thead><tbody>';
        foreach ($rec as $r) {
            $u = user_load((int)$r['user_id']); [$ic, $st] = IDC_STATUS[$r['status']] ?? ['', $r['status']];
            echo '<tr><td>' . e($u ? '@' . $u['username'] : 'Konto #' . (int)$r['user_id']) . '</td><td>' . gn_sym((string)$ic) . ' ' . e($st) . '</td><td>' . e((int)$r['decided_at'] ? date('d.m.Y H:i', (int)$r['decided_at']) : '–') . '</td><td>' . e((string)$r['decided_by']) . '</td>'
                . '<td>' . e((int)$r['valid_until'] ? date('d.m.Y', (int)$r['valid_until']) : (string)$r['reason']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div></div>';
}

/** kleines Kennzeichen in der Liste: Ampel oder Stand der Video-Hilfe */
function idc_h_vc_badge(?array $v, bool $stepup = false): string {
    if (!$v || (string)$v['file'] === '') return '<span class="muted small">–</span>';
    if (!$stepup) return '<span class="small">' . gn_ui('video') . ' ' . ($v['status'] === 'done' ? 'ja' : 'wartet') . '</span>';   // vor dem Step-up keine Werte
    if ($v['status'] === 'done' && ($res = vc_result($v))) {
        $m = $res['match'] ?? null;
        return $m ? '<span title="Video-Hilfe: Gesicht ' . e(VC_AMPEL[$m['ampel']][1]) . '">' . gn_sym(VC_AMPEL[$m['ampel']][0]) . ' ' . (int)$m['pct'] . ' %</span>' : '<span class="small">ohne Abgleich</span>';
    }
    return $v['status'] === 'error' ? '<span class="small red">Fehler</span>' : '<span class="small">wartet</span>';
}
/** Karte „🎥 Video-Hilfe“ neben der Kopie (nur mit Step-up, also nur aus admin_idc_view) */
function admin_idc_vc_card(array $me, string $rid, array $v): void {
    $v = vc_unreadable_reset($v);   // „fertig“, aber nicht mehr lesbar → zurück auf „wartet“ (neu auswerten möglich)
    echo '<div class="panel sz-m" id="idc-video"><div class="panel-title"><span>// ' . gn_img('m-filme', 22) . ' Video-Hilfe</span><span class="muted small">Aufgabe: ' . e(implode(' → ', array_map(fn($m) => VC_MOVES[$m][0], vc_task_of($v)['moves']))) . ' · ' . (int)$v['fetches'] . '× geholt</span></div>';
    if ((int)$v['fetches'] > 1) echo '<p class="small vc-note">Aufgabe ' . (int)$v['fetches'] . '× geholt (in 24 Stunden) – die Person hat neu gewürfelt.</p>';
    $res = $v['status'] === 'done' ? vc_result($v) : null;
    if ($res) {
        $sum = vc_summary($res);
        echo '<p class="vc-head">' . e($sum['short']) . '</p><ul class="vc-rows">';
        foreach ($sum['rows'] as [$ic, $txt, $cls]) echo '<li><span class="vc-ic vc-' . e($cls) . '" aria-hidden="true">' . gn_sym((string)$ic) . '</span><span>' . e($txt) . '</span></li>';
        echo '</ul><p class="muted small">Details: ' . (int)($res['one_face'] ?? 0) . ' von ' . (int)($res['frames'] ?? 0) . ' Bildern mit genau einem Gesicht · erkannte Bewegungen: '
            . e($res['seen'] ? implode(' → ', array_map(fn($m) => VC_MOVES[$m][1], $res['seen'])) : 'keine') . ($res['match'] ? ' · Ähnlichkeit (Kosinus) ' . e(number_format((float)$res['match']['cos'], 2, ',', '')) : '')
            . ($res['same_min'] !== null ? ' · gleiche Person über die Bilder ab ' . e(number_format((float)$res['same_min'], 2, ',', '')) : '') . '.</p>';
    } elseif ($v['status'] === 'error' && (int)$v['tries'] >= VC_TRIES) {
        echo '<p class="red" role="alert">' . gn_ui('warnung') . ' Auswertung fehlgeschlagen: ' . e(VC_ERR[(string)$v['err']] ?? 'unbekannt') . '. Bitte selbst prüfen – oder erneut versuchen.</p>';
    } elseif ((string)$v['err'] === 'unlesbar') {
        echo '<p class="red" role="alert">' . gn_ui('warnung') . ' Ergebnis nicht mehr lesbar – bitte neu auswerten.</p>';
    } else {
        echo '<p>Noch nicht ausgewertet' . ((string)$v['err'] !== '' ? ' (letzter Versuch: ' . e(VC_ERR[(string)$v['err']] ?? $v['err']) . ')' : '') . '.</p>';
    }
    if ($v['status'] !== 'done' && vc_available())
        echo idc_h_form('idc_vc_analyse', '<input type="hidden" name="rid" value="' . e($rid) . '"><button class="btn btn-sm">Jetzt auswerten</button>');
    $n = '';
    try { $n = vc_view_token($me, $rid); } catch (IdcError $e) { /* keine Bilder */ }
    if ($n !== '') echo '<img class="idc-img" src="admin.php?vc_img=' . e($rid) . '&amp;n=' . e($n) . '" alt="Einzelbilder des Videos der Anfrage ' . e(substr($rid, 0, 8)) . ' (nur für die Prüfung)" referrerpolicy="no-referrer" decoding="async">'
        . '<p class="muted small">' . (int)$v['nframes'] . ' Einzelbilder · Link gilt einmal und ' . (IDC_VIEW_TTL / 60) . ' Minuten.</p>';
    echo '<p class="small vc-note"><b>Nur eine Hilfe, kein Beweis.</b> „Aufgabe erfüllt“ ist nur ein Hinweis (kein Beweis für eine lebende Person), der Gesichtsabgleich kann irren (altes Passbild, Licht, Brille). '
        . 'Prüfe Geburtsdatum, Gültigkeit und Foto selbst – bestätigt wird nur von Hand (Besitzerin oder RootAdmin). Video, Gesichtsdaten und Ergebnis werden mit deiner Entscheidung gelöscht.</p></div>';
}
