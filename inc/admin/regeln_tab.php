<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – Reiter „📜 Regeln“ (Regel-Zentrale #107, Recht rules.manage; 🔞-Teil nur Besitzerin/RootAdmin mit 2FA-Anmeldung + 🔞 18+-Moderator, ohne erneute Abfrage).
 * Allgemeiner Teil + Ergänzung je Dienst (Webseite, GhostSocials, GhostPictures, GhostChat, GhostBot), Vorschau und Grenzprüfung je Ziel,
 * Fassungen (Vergleich, Zurückholen), Stand der Verteilung je Dienst, „Verteilen“ (Auftrag „regeln“ an den Root-Agent).
 * Logik + Sicherheit: inc/modules/regeln.php. Reine Darstellung im 4er-Raster (sz-*), Texte immer escaped.
 * Ansichten (Besitzerin 2026-12-19): Übersicht (admin.php?tab=regeln) · JSON (&ansicht=json&dienst=…&bereich=…) · Regel-Editor (&ansicht=editor) · Fassungen (&ansicht=fassungen).
 * Styles: assets/css/regeln-admin.css, Skript (Kopieren, Regel verschieben/löschen/hinzufügen, Textfelder wachsen): assets/js/regeln-editor.js (Klicks über data-act).
 */
require_once __DIR__ . '/../modules/regeln.php';

const RZ_ADMIN_TABS = ['regeln' => ['📜', 'Regeln', 'rules.manage']];
/** Aktion → Recht (admin.php guard_post: Herkunft + Formular-Schlüssel); 🔞 prüft zusätzlich rz18_guard im Modul (Besitzerin/RootAdmin, 2FA-Anmeldung, 18+-Moderator, kein Not-Aus) */
const RZ_ADMIN_ACTIONS = ['rz_save' => 'rules.manage', 'rz_restore' => 'rules.manage', 'rz_dist' => 'rules.manage',
    'rz18_check' => 'rules.manage', 'rz18_save' => 'rules.manage', 'rz18_form' => 'rules.manage',
    'rztr_check' => 'rules.manage', 'rztr_save' => 'rules.manage', 'rz18tr_check' => 'rules.manage', 'rz18tr_save' => 'rules.manage',
    'rzj_check' => 'rules.manage', 'rzj_save' => 'rules.manage', 'rze_save' => 'rules.manage', 'rz_dist_all' => 'rules.manage'];   // Regel-JSON, Regel-Editor, „Alle veralteten verteilen“ (18+ prüft das Modul)

function admin_rz_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user();
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    switch ($act) {
        case 'rz_save': return rz_save_sfw($me, (string)($in['dienst'] ?? ''), $in);
        case 'rz_restore': return rz_restore($me, (string)($in['dienst'] ?? ''), (string)($in['bereich'] ?? ''), (int)($in['version'] ?? 0), $in);
        case 'rz_dist': return rz_dist_request($me, (string)($in['ziel'] ?? ''), $in);
        case 'rze_save': return rz_editor_save($me, (string)($in['dienst'] ?? ''), $in);   // Regel-Editor (jugendfrei); 18+ geht über rz18_form
        case 'rz_dist_all': return rz_dist_all($me, $in);
        case 'rzj_check':    // Regel-JSON prüfen → Vorschau (noch nicht gespeichert); 18+: rz18_guard
            [$d, $b] = [(string)($in['dienst'] ?? ''), (string)($in['bereich'] ?? '')];
            if (!rz_valid_set($d, $b)) throw new InvalidArgumentException('Unbekannter Regel-Satz.');
            if (rz_is_18($b)) rz18_guard($me, $in, 'JSON Vorschau');
            elseif (!rz_may_sfw($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „Regeln“ (rules.manage).');
            if ($b === 'sfw' && ($_SESSION['rzj_draft']['bereich'] ?? '') === 'sfw') unset($_SESSION['rzj_draft']);
            $data = rz_json_parse((string)($in['json'] ?? ''), $d, $b);
            $_SESSION['rzj_draft'] = ['uid' => (int)$me['id'], 'dienst' => $d, 'bereich' => $b, 'data' => $data, 'until' => time() + 900];
            if ($b === 'sfw') $_SESSION['rzj_draft']['vorschau'] = bin2hex(random_bytes(16));
            return 'Geprüft: ' . rz_json_summary_text(rz_json_summary($data)) . ' – Vorschau unten, noch nicht gespeichert.';
        case 'rzj_save':
            $d = rz_tr_draft('rzj_draft', $me);
            if ((string)$d['dienst'] !== (string)($in['dienst'] ?? '') || (string)$d['bereich'] !== (string)($in['bereich'] ?? '')) throw new InvalidArgumentException('Der geprüfte Entwurf gehört zu einem anderen Satz – bitte JSON erneut prüfen.');
            if ($d['bereich'] === 'sfw' && (!isset($d['vorschau']) || ($in['vorschau'] ?? null) !== $d['vorschau'])) {
                throw new InvalidArgumentException('Die Vorschau ist nicht mehr aktuell. Bitte prüfe das JSON erneut.');
            }
            $msg = rz_json_apply($me, (array)$d['data'], $in);
            unset($_SESSION['rzj_draft']);
            return $msg;
        case 'rz18_check':   // JSON prüfen → Vorschau (noch nicht gespeichert); Vorschau nur für die Besitzerin
            rz18_guard($me, $in, 'Vorschau');
            $t = rz18_parse_json((string)($in['json'] ?? ''));
            $_SESSION['rz18_draft'] = ['uid' => (int)$me['id'], 'texts' => $t, 'until' => time() + 900];
            return 'Geprüft: ' . count($t) . ' Texte – Vorschau unten, noch nicht gespeichert.';
        case 'rz18_save':    // geprüften Entwurf aus der Sitzung speichern
            $d = $_SESSION['rz18_draft'] ?? null;
            if (!is_array($d) || (int)($d['uid'] ?? 0) !== (int)$me['id'] || (int)($d['until'] ?? 0) < time()) throw new InvalidArgumentException('Kein geprüfter Entwurf (oder abgelaufen) – bitte JSON erneut prüfen.');
            $msg = rz18_save($me, (array)$d['texts'], $in);
            unset($_SESSION['rz18_draft']);
            return $msg;
        case 'rztr_check':   // 🌐 Übersetzung (jugendfrei) prüfen → Vorschau
            if (!rz_may_sfw($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „Regeln“ (rules.manage).');
            $t = rz_tr_parse((string)($in['json'] ?? ''), (string)($in['lang'] ?? ''), false);
            $_SESSION['rztr_draft'] = ['uid' => (int)$me['id'], 'data' => $t, 'until' => time() + 900];
            return 'Geprüft: ' . implode(', ', array_map(fn($l) => $l . ' ' . count($t[$l]), array_keys($t))) . ' – Vorschau unten, noch nicht gespeichert.';
        case 'rztr_save':
            $d = rz_tr_draft('rztr_draft', $me);
            $msg = rz_tr_save_sfw($me, (array)$d['data']);
            unset($_SESSION['rztr_draft']);
            return $msg;
        case 'rz18tr_check': // 🔞 Übersetzung prüfen → Vorschau (rz18_guard: Besitzerin/RootAdmin, 2FA-Anmeldung, 18+-Moderator, kein Not-Aus)
            rz18_guard($me, $in, 'Übersetzung Vorschau');
            $t = rz_tr_parse((string)($in['json'] ?? ''), (string)($in['lang'] ?? ''), true);
            $_SESSION['rz18tr_draft'] = ['uid' => (int)$me['id'], 'data' => $t, 'until' => time() + 900];
            return 'Geprüft: ' . implode(', ', array_map(fn($l) => $l . ' ' . count($t[$l]), array_keys($t))) . ' – Vorschau unten, noch nicht gespeichert.';
        case 'rz18tr_save':
            rz18_guard($me, $in, 'Übersetzung speichern');
            $d = rz_tr_draft('rz18tr_draft', $me);
            $msg = rz18_tr_save($me, (array)$d['data'], $in);
            unset($_SESSION['rz18tr_draft']);
            return $msg;
        case 'rz18_form':    // einzelne Felder
            $t = [];
            foreach ((array)($in['t'] ?? []) as $k => $v) if (is_string($k) && isset(RZ_18_KEYS[$k]) && is_string($v)) $t[$k] = $v;
            return rz18_save($me, $t, $in);
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

/** geprüfter Übersetzungs-Entwurf aus der Sitzung (nur die eigene Person, 15 Minuten) */
function rz_tr_draft(string $slot, array $me, bool $throw = true): ?array {
    $d = $_SESSION[$slot] ?? null;
    if (!is_array($d) || (int)($d['uid'] ?? 0) !== (int)$me['id'] || (int)($d['until'] ?? 0) < time()) {
        if ($throw) throw new InvalidArgumentException('Kein geprüfter Entwurf (oder abgelaufen) – bitte JSON erneut prüfen.');
        return null;
    }
    return $d;
}
/** Stand der Übersetzungen als kleine Tabelle */
function rz_tr_stand_html(array $st): string {
    if (!$st) return '';
    $h = '<table class="rz-stand"><thead><tr><th scope="col">Sprache</th><th scope="col">aktuell</th><th scope="col">veraltet</th><th scope="col">fehlt (Deutsch)</th></tr></thead><tbody>';
    foreach ($st as $l => $c) $h .= '<tr><th scope="row">' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</th><td><span class="badge green">' . (int)$c['ok'] . '</span></td><td><span class="badge gold">' . (int)$c['veraltet'] . '</span></td><td>' . (int)$c['fehlt'] . '</td></tr>';
    return $h . '</tbody></table>';
}
/** Formular „Übersetzung einfügen (JSON)“ mit Sprachwahl */
function rz_tr_form_html(string $act, string $id, string $label, string $extra): string {
    $opt = '';
    foreach (RZ_TR_SPRACHEN as $l) $opt .= '<option value="' . e($l) . '">' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</option>';
    return '<label class="field" for="' . e($id) . '-l">Sprache (bei { "en": {…}, "fr": {…}, "ja": {…} } egal)</label><select id="' . e($id) . '-l" name="lang">' . $opt . '</select>'
        . '<label class="field" for="' . e($id) . '">' . e($label) . '</label><textarea id="' . e($id) . '" class="rz-json" name="json" maxlength="' . RZ_MAX_JSON_TR . '"></textarea>'
        . '<p>' . $extra . ' <button class="btn" name="action" value="' . e($act) . '">Prüfen &amp; Vorschau</button></p>';
}
/** Auftrag je Sprache (aufklappbar) */
function rz_tr_prompts_html(callable $prompt, string $what): string {
    $h = '';
    foreach (RZ_TR_SPRACHEN as $l) $h .= '<details><summary>' . e(RZ_SPRACHEN[$l][1] . ' ' . $what . ' ' . RZ_SPRACHEN[$l][0]) . '</summary><textarea class="rz-json" readonly aria-label="' . e($what . ' ' . RZ_SPRACHEN[$l][0]) . '">' . e($prompt($l)) . '</textarea></details>';
    return $h;
}

/** Stand-Abzeichen */
function rz_badge(array $s): string {
    $cls = ['aktuell' => 'green', 'veraltet' => 'gold', 'fehler' => 'red', 'angefragt' => '', 'nie' => ''][$s['state']] ?? '';
    return '<span class="badge ' . $cls . '">' . e(['aktuell' => 'aktuell', 'veraltet' => 'veraltet', 'fehler' => 'Fehler', 'angefragt' => 'angefragt', 'nie' => '– offen'][$s['state']] ?? '?') . '</span> <span class="muted small">' . e($s['text']) . '</span>';
}
/** Regel-Liste (Vorschau) */
function rz_list_html(array $items): string {
    if (!$items) return '<p class="muted small">Keine Regeln.</p>';
    $h = '<ol class="rz-list">';
    foreach ($items as $it) {
        $ph = !empty($it['placeholder']);
        $h .= '<li' . ($ph ? ' class="rz-ph"' : '') . '>' . ($it['titel'] !== '' ? '<strong>' . gn_sym((string)$it['icon']) . ' ' . e($it['titel']) . '</strong>: ' : '') . nl2br(e($it['text']), false)
            . ($it['hint'] !== '' ? ' <span class="muted">(' . e($it['hint']) . ')</span>' : '') . '</li>';
    }
    return $h . '</ol>';
}
function rz_limits_html(array $lim): string {
    if (!$lim) return '<p class="small rz-ok">Grenzen eingehalten.</p>';
    $h = '<ul class="rz-lim">';
    foreach ($lim as [$k, $t]) $h .= '<li class="' . ($k === 'fehler' ? 'rz-err' : 'muted') . '">' . gn_ui($k === 'fehler' ? 'fehler' : 'info') . ' ' . e($t) . '</li>';
    return $h . '</ul>';
}
/** Fassungen eines Satzes mit Vergleich zur aktiven + „zurückholen“ */
function rz_versions_html(string $dienst, string $bereich, array $active, string $extra = '', int $limit = 8): string {
    $vs = rz_versions($dienst, $bereich, $limit);
    if (!$vs) return '<p class="muted small">Noch keine gespeicherte Fassung – es gilt die Vorgabe.</p>';
    $h = '<details class="rz-ver"><summary>' . gn_img('countdown', 22) . ' Fassungen (' . count($vs) . ')</summary><ul>';
    foreach ($vs as $v) {
        $h .= '<li><strong>' . (int)$v['version'] . '</strong> · ' . e(date('d.m.Y H:i', (int)$v['created'])) . ' · ' . e((string)$v['user_name']) . ($v['notiz'] !== '' ? ' · <span class="muted">' . e((string)$v['notiz']) . '</span>' : '')
            . ($v['status'] === 'aktiv' ? ' <span class="badge green">aktiv</span>' : '');
        if ($v['status'] !== 'aktiv') {
            $old = rz_version_items($dienst, $bereich, (int)$v['version']) ?? [];
            $diff = rz_diff($old, $active);
            $h .= '<details><summary>Unterschied zur aktiven Fassung (' . count($diff) . ')</summary><pre class="rz-diff">';
            foreach ($diff as [$sg, $l]) $h .= '<span class="' . ($sg === '+' ? 'rz-add' : 'rz-del') . '">' . e($sg . ' ' . $l) . "</span>\n";
            $h .= '</pre></details><form method="POST" class="rz-inline"><input type="hidden" name="tab" value="regeln"><input type="hidden" name="dienst" value="' . e($dienst) . '">'
                . '<input type="hidden" name="bereich" value="' . e($bereich) . '"><input type="hidden" name="version" value="' . (int)$v['version'] . '">' . $extra
                . '<button class="btn btn-sm" name="action" value="rz_restore">↩ als neue Fassung übernehmen</button></form>';
        }
        $h .= '</li>';
    }
    return $h . '</ul></details>';
}

// ---------------------------------------------------------------- Ansichten

/** Hinweis für 18+-Formulare: „Anmeldung mit 2FA“ oder der Grund, warum es nicht geht (nie Passwort-/Code-Felder – Zentrale ohne doppelte 2FA, 2026-12-19) */
function rz_step_html(array $me): string {
    return function_exists('sv_stepup_ok') && sv_stepup_ok($me) ? '<span class="muted small">Anmeldung mit 2FA</span>' : sv_stepup_fields($me);
}
/** Adresse einer Ansicht (für href, schon escaped) */
function rz_url(string $ansicht, string $dienst, string $bereich): string {
    return 'admin.php?tab=regeln&amp;ansicht=' . e($ansicht) . '&amp;dienst=' . e($dienst) . '&amp;bereich=' . e($bereich);
}
/** Formular-Kopf: Reiter + Rückkehr zur selben Ansicht nach dem Speichern (back_q wird von admin.php nur mit [a-z0-9&=_.-] angenommen) */
function rz_form_head(string $ansicht, string $dienst, string $bereich): string {
    return '<input type="hidden" name="tab" value="regeln"><input type="hidden" name="dienst" value="' . e($dienst) . '"><input type="hidden" name="bereich" value="' . e($bereich) . '">'
        . '<input type="hidden" name="back_q" value="ansicht=' . e($ansicht) . '&amp;dienst=' . e($dienst) . '&amp;bereich=' . e($bereich) . '">';
}
/** Stand-Zeile eines Ziels: Symbol + Wort (nie nur Farbe) */
function rz_state_html(array $s): string {
    $m = ['aktuell' => ['✅', 'aktuell', 'green'], 'veraltet' => ['⚠', 'veraltet', 'gold'], 'nie' => ['⚠', 'noch nie verteilt', 'gold'], 'fehler' => ['❌', 'Fehler', 'red'], 'angefragt' => ['⏳', 'angefragt', '']][$s['state']] ?? ['?', '?', ''];
    return '<span class="badge ' . $m[2] . '">' . gn_sym((string)$m[0]) . ' ' . e($m[1]) . '</span>';
}
/** Sprach-Abdeckung als kleine Abzeichen: DE ist die Quelle, EN/FR/JP aktuell | veraltet | teilweise | fehlt */
function rz_langs_html(array $st): string {
    $h = '<ul class="rz-langs" aria-label="Sprachen"><li><span class="badge green" title="Deutsch ist die Quelle">DE</span></li>';
    foreach ($st as $l => $c) {
        $lab = RZ_SPRACHEN[$l][1] . ' ' . ($l === 'ja' ? 'JP' : strtoupper($l));
        if ($c['gesamt'] === 0) { $h .= '<li><span class="badge">' . e($lab) . ' –</span></li>'; continue; }
        if ($c['veraltet'] > 0) { $cls = 'gold'; $tx = $c['veraltet'] . ' veraltet'; }
        elseif ($c['fehlt'] === $c['gesamt']) { $cls = ''; $tx = '– fehlt'; }
        elseif ($c['fehlt'] > 0) { $cls = 'gold'; $tx = '◐ ' . $c['ok'] . '/' . $c['gesamt']; }
        else { $cls = 'green'; $tx = $c['ok'] . '/' . $c['gesamt']; }
        $h .= '<li><span class="badge ' . $cls . '" title="' . e(RZ_SPRACHEN[$l][0] . ': ' . $c['ok'] . ' aktuell, ' . $c['veraltet'] . ' veraltet, ' . $c['fehlt'] . ' fehlt') . '">' . e($lab . ' ' . $tx) . '</span></li>';
    }
    return $h . '</ul>';
}

function admin_rz_view(): void {
    $me = current_user();
    $a = (string)($_GET['ansicht'] ?? '');
    if (in_array($a, ['json', 'editor', 'fassungen'], true)) {
        $d = (string)($_GET['dienst'] ?? ''); $b = (string)($_GET['bereich'] ?? 'sfw');
        if (rz_valid_set($d, $b)) { rz_sub_view($a, $d, $b, $me); return; }
    }
    rz_overview($me);
}

/** Übersicht: Stand & Verteilen, je Dienst eine kleine Karte, Vorlagen eingeklappt, 🔞 ganz unten */
function rz_overview(?array $me): void {
    $owner = rz18_may_view($me);
    $panic = rz_panic();
    $mayDist = function_exists('sv_can_act') && sv_can_act($me);
    echo '<div class="grid2 rz-wrap">';

    // ---- Stand je Ziel + EIN Knopf
    $pendingSfw = false;
    $rows = ''; $stale = 0; $stale18 = 0;
    foreach (RZ_ZIELE as $z => [$name, $r18, , $dist]) {
        if ($r18 && !$owner) continue;
        $s = rz_dist_state($z);
        if ($dist && !($r18 && $panic)) {
            if (in_array($s['state'], ['veraltet', 'nie', 'fehler'], true)) { $stale++; if ($r18) $stale18++; }
            if (!$r18 && $s['state'] === 'angefragt') $pendingSfw = true;
            $cell = rz_state_html($s) . ' <span class="muted small">' . e($s['text']) . '</span>';
        } elseif ($z === 'discord' || $z === 'discord18') $cell = '<span class="badge">holt selbst</span> <span class="muted small">GhostBot holt über „rules.get“ · ' . e($s['text']) . '</span>';
        else $cell = '<span class="badge green">liest direkt</span> <span class="muted small">immer die aktuelle Fassung</span>';
        $rows .= '<tr><th scope="row">' . e($name) . '</th><td>' . $cell . '</td></tr>';
    }
    echo '<div class="panel sz-xl" id="rz-stand"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Regel-Zentrale – Stand &amp; Verteilen</span><a class="small" href="regeln.php" target="_blank" rel="noopener">Regelseite ansehen ↗</a></div>'
        . '<p class="muted small">Eine Stelle für alle Regeln: allgemeiner Teil + Ergänzung je Dienst. „Verteilen“ gibt dem Server einen Auftrag (nur der Zielname, nie der Text) – er holt die Regeln selbst und meldet zurück.</p>'
        . '<table class="rz-stand"><thead><tr><th scope="col">Ziel</th><th scope="col">Stand</th></tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<form method="POST" class="rz-distform"><input type="hidden" name="tab" value="regeln">'
        . (function_exists('sv_needs_code') && sv_needs_code('regeln', $me) && $stale ? '<label class="rz-inl">Server-Code <input name="otp" inputmode="numeric" pattern="\d{6}" placeholder="123456" aria-label="Server-Code" autocomplete="one-time-code" class="rz-otp"></label> ' : '')
        . ($stale18 && $owner && !$panic ? rz_step_html($me) . ' ' : '')
        . '<button class="btn btn-gold" name="action" value="rz_dist_all"' . (!$stale || !$mayDist ? ' disabled' : '') . '>Alle veralteten verteilen' . ($stale ? ' (' . $stale . ')' : '') . '</button> '
        . ($stale ? '' : '<span class="muted small">' . ($pendingSfw ? 'Verteilung angefragt.' : 'Alles aktuell.') . '</span>')
        . (!$mayDist ? '<span class="muted small">Verteilen braucht zusätzlich Server-Rechte (RootAdmin oder „System“ mit Server-Code).</span>' : '')
        . '</form>'
        . (!$owner ? '<p class="muted small">18+-Regeln (GhostStrip, GhostChat--Räume, GhostBot-18+-Bereich, 18++) bearbeitet und verteilt nur die Besitzerin bzw. RootAdmin – mit 2FA-Anmeldung und eigenem Verified 18+.</p>' : '') . '</div>';

    // ---- je Dienst eine Karte (jugendfrei)
    foreach (RZ_SFW_DIENSTE as $d) echo rz_set_card($d, 'sfw');

    // ---- Vorschau + Grenzprüfung (eingeklappt)
    echo '<div class="panel sz-xl" id="rz-vorschau"><details><summary class="rz-sum">' . gn_img('suche', 22) . ' Vorschau &amp; Grenzprüfung je Ziel</summary>'
        . '<p class="muted small">So kommen die Regeln beim Dienst an. GhostSocials: höchstens ' . RZ_MASTODON_MAX . ' Zeichen je Regel (Rest in den Hinweis). GhostPictures/GhostStrip: höchstens '
        . RZ_PIXELFED_MAX_RULES . ' Regeln, je ' . RZ_PIXELFED_MIN . '–' . RZ_PIXELFED_MAX . ' Zeichen. Fehler sperren das Verteilen.</p>';
    foreach (RZ_ZIELE as $z => [$name, $r18]) {
        if ($r18 && (!$owner || $panic)) continue;
        $items = rz_compose($z, true);
        $real = array_values(array_filter($items, fn($it) => empty($it['placeholder'])));
        echo '<details><summary>' . e($name) . ' – ' . count($real) . ' Regeln</summary>' . rz_limits_html(rz_limits($z, $real)) . rz_list_html($items) . '</details>';
    }
    echo '</details></div>';

    // ---- Vorlagen & Aufträge (eingeklappt): Übersetzung einfügen + Aufträge für Grok/Claude
    $trd = $me ? rz_tr_draft('rztr_draft', $me, false) : null;
    echo '<div class="panel sz-xl" id="rz-tr"><details' . ($trd ? ' open' : '') . '><summary class="rz-sum">' . gn_img('marktplatz', 22) . ' Vorlagen &amp; Aufträge für Grok/Claude – Sammel-Übersetzung (jugendfrei)</summary>'
        . '<p class="muted small">Bequemer ist das JSON je Dienst (Karte → „{ } JSON“, dort steckt alles in einem). Hier: eine Sprache für alle Dienste auf einmal. Deutsch ist die Quelle; fehlt eine Übersetzung, steht dort der deutsche Text; ändert sich der deutsche Text, gilt sie als „veraltet“. GhostPictures und GhostChat bleiben deutsch.</p>'
        . '<form method="POST" class="rz-tool"><input type="hidden" name="tab" value="regeln">' . rz_tr_stand_html(rz_tr_stand(false))
        . rz_tr_form_html('rztr_check', 'rztr-json', 'JSON: { "allgemein.r1": {"titel": …, "text": …, "hinweis": …}, … }', '') . '</form>'
        . '<div class="rz-tool"><h3 class="small">' . gn_img('ghostbot', 22) . ' Übersetzungs-Auftrag</h3><p class="muted small">Enthält die aktuellen deutschen Texte und verlangt genau JSON mit festen Schlüsseln zurück.</p>' . rz_tr_prompts_html('rz_tr_prompt', 'Auftrag') . '</div>';
    if ($trd) {
        $src = rz_tr_source_sfw();
        echo '<form method="POST" class="rz-tool"><input type="hidden" name="tab" value="regeln"><h3>' . gn_img('transparenz', 22) . ' Übersetzung – Vorschau (nicht gespeichert)</h3>';
        foreach ((array)$trd['data'] as $l => $vals) {
            echo '<h4 class="small">' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</h4><ol class="rz-list">';
            foreach ($vals as $k => $v) echo '<li><span class="rz-key">' . e($k) . '</span> <span class="muted small">' . e(rz_line(['titel' => $src[$k]['titel'] ?? '', 'text' => $src[$k]['text'] ?? ''])) . '</span><br>'
                . ($v === null ? '<em class="muted">wird entfernt (Deutsch)</em>' : '<span lang="' . e($l) . '">' . ($v['titel'] !== '' ? '<strong>' . e($v['titel']) . '</strong>: ' : '') . nl2br(e($v['text']), false) . ($v['hinweis'] !== '' ? ' <span class="muted">(' . e($v['hinweis']) . ')</span>' : '') . '</span>') . '</li>';
            echo '</ol>';
        }
        echo '<p><button class="btn btn-gold" name="action" value="rztr_save">Übersetzung speichern</button></p></form>';
    }
    echo '</details></div>';

    // ---- 🔞 ganz unten: nur wer den 🔞-Teil sehen darf (rz18_may_view)
    if ($owner && $panic) echo '<div class="panel sz-xl"><div class="panel-title"><span>// 18+-Regeln</span></div><p>Not-Aus ist an – 18+-Regeln sind ausgeblendet und gesperrt.</p></div>';
    if ($owner && !$panic) rz18_view($me);
    echo '</div>';
}

/** kleine Karte eines Satzes: Anzahl, Fassung, zuletzt geändert, Sprachen, Knöpfe */
function rz_set_card(string $d, string $b): string {
    [$ic, $nm, $sub] = RZ_DIENSTE[$d];
    $r18 = rz_is_18($b);
    $set = rz_set($d, $b);
    if ($r18) {
        $keys = array_keys(array_filter(RZ_18_KEYS, fn($k) => $k[0] === $d && $k[1] === $b));
        $filled = count(array_filter(rz18_items($d, $b), fn($it) => $it['text'] !== ''));
        $count = $filled . ' von ' . count($keys) . ' Texten';
    } else $count = count($set['items']) . ' Regeln';
    $when = $set['version'] ? 'zuletzt ' . e($set['user_name'] !== '' ? $set['user_name'] : '–') . ', ' . e(date('d.m.Y H:i', $set['created'])) : 'noch nichts gespeichert – es gilt die Vorgabe';
    $id = 'rz-' . $b . '-' . $d;
    return '<div class="panel sz-m rz-set" id="' . e($id) . '"><div class="panel-title"><span>// ' . gn_sym((string)$ic) . ' ' . e($nm . ($b === 'sfw' ? ($d === 'allgemein' ? '' : ' – Ergänzung') : ' · ' . RZ_BEREICHE[$b])) . '</span><span class="muted small">' . e($sub) . '</span></div>'
        . '<p class="rz-meta"><strong>' . e($count) . '</strong> · ' . ($set['version'] ? 'Fassung ' . $set['version'] : 'Vorgabe') . '<br><span class="muted small">' . $when . '</span></p>'
        . rz_langs_html(rz_set_tr_stand($d, $b))
        . '<p class="rz-btns"><a class="btn btn-sm" href="' . rz_url('json', $d, $b) . '">{ } JSON</a> <a class="btn btn-sm" href="' . rz_url('editor', $d, $b) . '">Editor</a> <a class="btn btn-sm" href="' . rz_url('fassungen', $d, $b) . '">Fassungen</a></p></div>';
}

/** 🔞-Abschnitt (nur Besitzerin, ohne Not-Aus): Karten je Satz + eingeklappte Vorlagen/Aufträge */
function rz18_view(array $me): void {
    $texts = rz18_texts();
    $draft = $_SESSION['rz18_draft'] ?? null;
    if (!is_array($draft) || (int)($draft['uid'] ?? 0) !== (int)$me['id'] || (int)($draft['until'] ?? 0) < time()) $draft = null;
    $trd = rz_tr_draft('rz18tr_draft', $me, false);

    echo '<div class="panel sz-xl" id="rz18"><div class="panel-title"><span>// 18+-Regeln (nur Besitzerin)</span><a class="small" href="regeln18.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>'
        . '<p class="muted small">Feste Schlüssel – leere Texte erscheinen als Platzhalter und gehen nie an einen Dienst. Der Schutzsatz „' . e(RZ_18_SCHUTZ) . '“ wird immer per Code angehängt. '
        . '18+-Regeln gehen nur an GhostStrip, die-Räume von GhostChat, den 18+-Bereich von GhostBot und regeln18.php – nie an jugendfreie Ziele. Bearbeiten und Speichern mit 2FA-Anmeldung und dem Recht „18+-Moderator“ – ohne erneute Abfrage.</p></div>';
    foreach (rz_sets_18() as [$d, $b]) echo rz_set_card($d, $b);

    // Vorlagen & Aufträge (eingeklappt)
    echo '<div class="panel sz-xl" id="rz18-tools"><details' . ($draft || $trd ? ' open' : '') . '><summary class="rz-sum">' . gn_img('marktplatz', 22) . ' Vorlagen &amp; Aufträge für Grok – alle 18+-Texte auf einmal</summary>'
        . '<form method="POST" class="rz-tool"><input type="hidden" name="tab" value="regeln"><h3>' . gn_img('ghostpad', 22) . ' Texte bearbeiten → JSON einfügen</h3>'
        . '<label class="field" for="rz18-json">JSON von Grok: <code>{"schlüssel": "Text", …}</code> – nur die festen Schlüssel</label>'
        . '<textarea id="rz18-json" class="rz-json" name="json" maxlength="' . RZ_MAX_JSON . '" placeholder="{&quot;a18_alter&quot;: &quot;…&quot;}"></textarea>'
        . '<p>' . rz_step_html($me) . ' <button class="btn" name="action" value="rz18_check">Prüfen &amp; Vorschau</button></p></form>';
    $tpl = [];
    foreach (RZ_18_KEYS as $k => $_) $tpl[$k] = $texts[$k] ?? '';
    echo '<div class="rz-tool"><h3>' . gn_img('marktplatz', 22) . ' Schlüssel-Vorlage</h3><p class="muted small">Aktueller Stand als JSON (zum Kopieren in Grok):</p>'
        . '<textarea class="rz-json" readonly aria-label="Vorlage">' . e(json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</textarea></div>'
        . '<div class="rz-tool"><h3>' . gn_img('ghostbot', 22) . ' Auftrag für Grok</h3><p class="muted small">DE + EN, alle festen Schlüssel und harte Grenzen – komplett in Grok einfügen:</p>'
        . '<textarea class="rz-json" readonly aria-label="Auftrag für Grok">' . e(rz18_prompt()) . '</textarea></div>';
    if ($draft) {
        echo '<form method="POST" class="rz-tool"><input type="hidden" name="tab" value="regeln"><h3>' . gn_img('transparenz', 22) . ' Vorschau (nicht gespeichert)</h3><ol class="rz-list">';
        foreach ((array)$draft['texts'] as $k => $t) {
            [, , $ic, $ti] = RZ_18_KEYS[$k];
            echo '<li><span class="rz-key">' . e($k) . '</span> <strong>' . gn_sym((string)$ic) . ' ' . e($ti) . '</strong>: ' . ($t === '' ? '<span class="rz-ph">' . e(rz18_placeholder($k)) . '</span>' : nl2br(e($t), false)) . '</li>';
        }
        echo '<li><strong>' . gn_ui('stopp') . ' ' . e(RZ_18_SCHUTZ_TITEL) . '</strong>: ' . e(RZ_18_SCHUTZ) . ' <span class="muted small">(per Code)</span></li></ol>'
            . '<p>' . rz_step_html($me) . ' <button class="btn btn-gold" name="action" value="rz18_save">Speichern</button></p></form>';
    }
    echo '<form method="POST" class="rz-tool"><input type="hidden" name="tab" value="regeln"><h3>' . gn_img('domains', 22) . ' 18+-Übersetzung einfügen (JSON)</h3>'
        . '<p class="muted small">Englisch, Französisch, Japanisch – Text je fester Schlüssel; Überschriften und Schutzsatz übersetzt der Code. Fehlt eine Übersetzung, steht der deutsche Text. '
        . 'Geht nur an regeln18.php und den 18+-Bereich des GhostBot (GhostStrip und die-Räume von GhostChat bleiben deutsch).</p>'
        . rz_tr_stand_html(rz_tr_stand(true))
        . rz_tr_form_html('rz18tr_check', 'rz18tr-json', 'JSON: {"a18_alter": "…", …} oder { "en": {…}, "fr": {…}, "ja": {…} }', rz_step_html($me)) . '</form>'
        . '<div class="rz-tool"><h3>' . gn_img('ghostbot', 22) . ' Übersetzungs-Auftrag für Grok</h3><p class="muted small">Mit den harten Grenzen und den aktuellen deutschen Texten:</p>' . rz_tr_prompts_html('rz18_prompt', 'Auftrag') . '</div>';
    if ($trd) {
        $src = rz18_tr_source();
        echo '<form method="POST" class="rz-tool"><input type="hidden" name="tab" value="regeln"><h3>' . gn_img('transparenz', 22) . ' 18+-Übersetzung – Vorschau (nicht gespeichert)</h3>';
        foreach ((array)$trd['data'] as $l => $vals) {
            $li = array_search($l, RZ_TR_SPRACHEN, true);
            echo '<h4 class="small">' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</h4><ol class="rz-list">';
            foreach ($vals as $k => $v) echo '<li><span class="rz-key">' . e($k) . '</span> <strong lang="' . e($l) . '">' . e(RZ_18_KEYS[$k][2] . ' ' . (RZ_18_TITEL_TR[$k][$li] ?? '')) . '</strong>: '
                . ($v === null ? '<em class="muted">wird entfernt (Deutsch)</em>' : '<span lang="' . e($l) . '">' . nl2br(e($v), false) . '</span>' . (($src[$k] ?? '') === '' ? ' <span class="muted small">(noch kein deutscher Text – erscheint erst, wenn es ihn gibt)</span>' : '')) . '</li>';
            echo '<li><strong lang="' . e($l) . '">' . e(RZ_18_SCHUTZ_TITEL_TR[$l]) . '</strong>: <span lang="' . e($l) . '">' . e(RZ_18_SCHUTZ_TR[$l]) . '</span> <span class="muted small">(per Code)</span></li></ol>';
        }
        echo '<p>' . rz_step_html($me) . ' <button class="btn btn-gold" name="action" value="rz18tr_save">Übersetzung speichern</button></p></form>';
    }
    echo '</details></div>';
}

/** Unterseiten: JSON, Regel-Editor, Fassungen eines Satzes */
function rz_sub_view(string $a, string $d, string $b, ?array $me): void {
    $r18 = rz_is_18($b);
    $owner = rz18_may_view($me);
    $titles = ['json' => '{ } JSON', 'editor' => 'Regel-Editor', 'fassungen' => 'Fassungen'];
    $deny = '';
    if ($r18 && !$owner) $deny = '-Regeln bearbeitet und verteilt nur die Besitzerin bzw. RootAdmin – mit 2FA-Anmeldung und eigenem Verified 18+.';
    elseif ($r18 && rz_panic()) $deny = 'Not-Aus ist an – 18+-Regeln sind gesperrt, bis die Besitzerin ihn aufhebt.';
    elseif (!$r18 && !rz_may_sfw($me)) $deny = 'Dafür fehlt das Recht „Regeln“ (rules.manage).';
    // Der Editor ist selbst das Raster (Formular = grid2): so liegen die Karten direkt im Raster – sz-m = 2 nebeneinander
    $form = $a === 'editor' && $deny === '';
    echo $form ? '<form method="POST" class="grid2 rz-wrap rz-form" data-rz-editor data-rz-list data-rz-max="' . RZ_MAX_ITEMS . '">' . rz_form_head('editor', $d, $b) : '<div class="grid2 rz-wrap">';
    echo '<div class="panel sz-xl rz-nav"><div class="panel-title"><span>// ' . e($titles[$a]) . ' – ' . e(rz_set_name($d, $b)) . '</span>'
        . '<a class="small" href="admin.php?tab=regeln">← Übersicht</a></div><nav class="rz-tabs" aria-label="Ansicht">';
    foreach ($titles as $k => $t) echo '<a class="btn btn-sm' . ($k === $a ? ' rz-on' : '') . '" href="' . rz_url($k, $d, $b) . '"' . ($k === $a ? ' aria-current="page"' : '') . '>' . e($t) . '</a> ';
    echo '</nav></div>';
    if ($deny !== '') { echo '<div class="panel sz-xl"><p>' . e($deny) . '</p></div></div>'; return; }
    if ($a === 'json') rz_json_view($d, $b, $me);
    elseif ($a === 'editor') rz_editor_view($d, $b, $me);
    else {
        $set = rz_set($d, $b);
        echo '<div class="panel sz-xl" id="fassungen"><p class="muted small">' . ($set['version'] ? 'Aktiv: Fassung ' . $set['version'] . '. ' : '') . 'Eine alte Fassung zurückholen kopiert sie als neue Fassung – nichts geht verloren.</p>'
            . rz_versions_html($d, $b, $set['items'], rz_form_head('fassungen', $d, $b) . ($r18 ? rz_step_html($me) . ' ' : ''), 15) . '</div>';
    }
    echo $form ? '</form>' : '</div>';
}

/** JSON je Satz: kopieren → einfügen → prüfen → Vorschau → speichern */
function rz_json_view(string $d, string $b, array $me): void {
    $r18 = rz_is_18($b);
    $draft = rz_tr_draft('rzj_draft', $me, false);
    if ($draft && ($draft['dienst'] !== $d || $draft['bereich'] !== $b)) $draft = null;
    $exp = rz_json_text(rz_json_export($d, $b));
    echo '<div class="panel sz-m rz-json-card"><div class="panel-title"><span>// 1 · Aktuelle Fassung</span></div>'
        . '<p class="muted small">Alle Sprachen in einem JSON. Kopieren, in Grok/Claude/Editor ändern oder übersetzen lassen, unten wieder einfügen.</p>'
        . '<label class="field" for="rzj-export">JSON (nur lesen)</label><textarea id="rzj-export" class="rz-json" readonly rows="14">' . e($exp) . '</textarea>'
        . '<p><button type="button" class="btn" data-act="rz-copy" data-target="rzj-export">Aktuelle Fassung als JSON kopieren</button> <span class="muted small" data-rz-status role="status" aria-live="polite"></span></p></div>';
    echo '<form method="POST" class="panel sz-m rz-json-card">' . rz_form_head('json', $d, $b) . '<div class="panel-title"><span>// 2 · JSON einfügen</span></div>'
        . '<p class="muted small">Prüfen zeigt zuerst nur eine Vorschau – gespeichert wird erst im nächsten Schritt.</p>'
        . '<label class="field" for="rzj-in">Geändertes JSON</label><textarea id="rzj-in" class="rz-json" name="json" rows="14" maxlength="' . RZ_MAX_JSON_TR . '" placeholder="{ &quot;de&quot;: [ … ], &quot;en&quot;: { … } }"></textarea>'
        . '<p>' . ($r18 ? rz_step_html($me) . ' ' : '') . '<button class="btn" name="action" value="rzj_check">Prüfen &amp; Vorschau</button></p></form>';
    if ($draft) {
        $data = (array)$draft['data']; $sum = rz_json_summary($data);
        $lab = ['neu' => 'neu', 'geaendert' => 'geändert', 'gleich' => '= gleich'];
        echo '<form method="POST" class="panel sz-xl" id="rzj-vorschau">' . rz_form_head('json', $d, $b) . '<div class="panel-title"><span>// 3 · Vorschau (nicht gespeichert)</span></div>';
        if ($b === 'sfw') echo '<input type="hidden" name="vorschau" value="' . e($draft['vorschau'] ?? '') . '">';
        if ($sum['de'] !== null) {
            $x = $sum['de'];
            echo '<h3 class="small">Deutsch – ' . $x['neu'] . ' neu, ' . $x['geaendert'] . ' geändert, ' . $x['gleich'] . ' gleich' . ($x['entfernt'] ? ', <strong>' . $x['entfernt'] . ' entfernt</strong>' : '') . ($x['reihenfolge'] ? ', Reihenfolge geändert' : '') . ($x['neu'] + $x['geaendert'] + $x['entfernt'] === 0 && !$x['reihenfolge'] ? ' – keine neue Fassung' : ' → neue Fassung') . '</h3><ol class="rz-list">';
            foreach ($x['zeilen'] as [$st, $ic, $ti, $tx, $key]) echo '<li><span class="badge ' . ($st === 'gleich' ? '' : 'gold') . '">' . e($lab[$st]) . '</span> ' . ($key !== '' ? '<span class="rz-key">' . e($key) . '</span> ' : '')
                . '<strong>' . e(trim($ic . ' ' . $ti)) . '</strong>' . ($ti !== '' ? ': ' : '') . ($tx === '' ? '<span class="rz-ph">' . e($r18 ? rz18_placeholder($key) : '') . '</span>' : e(mb_strlen($tx) > 160 ? mb_substr($tx, 0, 160) . '…' : $tx)) . '</li>';
            echo '</ol>';
        }
        foreach ($sum['tr'] as $l => $c) echo '<p><strong>' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</strong>: ' . $c['neu'] . ' neu, ' . $c['geaendert'] . ' geändert, ' . $c['entfernt'] . ' entfernt, ' . $c['gleich'] . ' unverändert</p>';
        echo '<p>' . ($r18 ? rz_step_html($me) . ' ' : '') . '<button class="btn btn-gold" name="action" value="rzj_save">Speichern</button></p></form>';
    }
    // Format-Hilfe
    if ($r18) $ex = ['dienst' => $d, 'bereich' => $b, 'de' => [array_key_first(array_filter(RZ_18_KEYS, fn($k) => $k[0] === $d && $k[1] === $b)) => 'Text …'], 'en' => ['…' => 'Text …']];
    else $ex = ['dienst' => $d, 'bereich' => 'sfw', 'de' => [['id' => 'r1', 'symbol' => '🤝', 'titel' => 'Respekt', 'text' => 'Sei freundlich …', 'hinweis' => ''], ['symbol' => '🚫', 'titel' => 'Neue Regel (ohne id)', 'text' => '…']], 'en' => ['r1' => ['titel' => 'Respect', 'text' => 'Be kind …', 'hinweis' => '']]];
    echo '<div class="panel sz-xl"><details><summary class="rz-sum">' . gn_img('m-quellen', 22) . ' Format</summary><ul class="small">'
        . ($r18 ? '<li><code>de</code>: Objekt <code>{ "schlüssel": "Text" }</code> – nur die festen Schlüssel dieses Satzes; Überschriften und Schutzsatz setzt der Code. <code>en</code>, <code>fr</code>, <code>ja</code> genauso.</li>'
            : '<li><code>de</code>: Liste der Regeln in der gewünschten Reihenfolge (oder Objekt <code>{ "r1": {…} }</code>). <code>id</code> (r1, r2 …) hält Übersetzungen an ihrer Regel – eine neue Regel hat keine <code>id</code>. Fehlt eine Regel in der Liste, wird sie entfernt.</li>'
            . '<li><code>en</code>, <code>fr</code>, <code>ja</code>: <code>{ "r1": {"titel", "text", "hinweis"} }</code>; alles leer = Übersetzung entfernen; fehlende Regeln bleiben unverändert.</li>')
        . '<li>Deutsch gespeichert = neue Fassung (nur bei Änderung). Nur <code>de</code>, <code>en</code>, <code>fr</code>, <code>ja</code>, <code>dienst</code>, <code>bereich</code> sind erlaubt; Längen wie im Editor (Titel ' . RZ_MAX_TITEL . ', Text ' . RZ_MAX_TEXT . ($r18 ? '' : ', Hinweis ' . RZ_MAX_HINT) . ' Zeichen).</li></ul>'
        . '<textarea class="rz-json" readonly rows="10" aria-label="Beispiel">' . e(rz_json_text($ex)) . '</textarea></details></div>';
}

/** eine Regel-Karte (jugendfrei); $i = Feldindex, $num = Nummer für die Beschriftung (JS zählt neu) */
function rz_rule_card(string $d, $i, array $it, int $num): string {
    $id = 'rzr-' . $d . '-' . $i;
    return '<div class="panel sz-m rz-card" data-rz-rule><input type="hidden" name="r_id[' . $i . ']" value="' . e($it['key']) . '">'
        . '<div class="rz-head"><div class="rz-f rz-sym"><label class="field" for="' . $id . '-i">Symbol</label><input type="text" id="' . $id . '-i" name="r_icon[' . $i . ']" maxlength="4" value="' . e($it['icon']) . '" autocomplete="off"></div>'
        . '<div class="rz-f rz-tit"><label class="field" for="' . $id . '-t">Titel</label><input type="text" id="' . $id . '-t" name="r_titel[' . $i . ']" maxlength="' . RZ_MAX_TITEL . '" value="' . e($it['titel']) . '" autocomplete="off"></div>'
        . '<div class="rz-act" role="group" aria-label="Regel bewegen oder löschen">'
        . '<button type="button" class="btn btn-sm rz-ib" data-act="rz-up" data-rz-lab="nach oben" aria-label="Regel ' . $num . ' nach oben" title="Nach oben">↑</button>'
        . '<button type="button" class="btn btn-sm rz-ib" data-act="rz-down" data-rz-lab="nach unten" aria-label="Regel ' . $num . ' nach unten" title="Nach unten">↓</button>'
        . '<button type="button" class="btn btn-sm btn-danger rz-ib" data-act="rz-del" data-rz-lab="löschen" aria-label="Regel ' . $num . ' löschen" title="Regel löschen"></button></div></div>'
        . '<div class="rz-body"><div class="rz-f"><label class="field" for="' . $id . '-x">Text</label><textarea id="' . $id . '-x" name="r_text[' . $i . ']" rows="2" maxlength="' . RZ_MAX_TEXT . '" data-rz-grow>' . e($it['text']) . '</textarea></div>'
        . '<details class="rz-hint"' . ($it['hint'] !== '' ? ' open' : '') . '><summary>＋ Hinweis</summary><label class="field" for="' . $id . '-h">Hinweis (optional)</label>'
        . '<textarea id="' . $id . '-h" name="r_hint[' . $i . ']" rows="1" maxlength="' . RZ_MAX_HINT . '" data-rz-grow>' . e($it['hint']) . '</textarea></details></div></div>';
}

/** Regel-Editor: kompakte Karten (2 nebeneinander, Handy 1); 18+: nur Text je fester Schlüssel. Das Formular (grid2) öffnet rz_sub_view. */
function rz_editor_view(string $d, string $b, array $me): void {
    if (rz_is_18($b)) {
        $texts = rz18_texts();
        echo '<div class="panel sz-xl"><p class="muted small">Symbol und Titel stehen fest im Code – hier ist nur der Text bearbeitbar. Der Schutzsatz kommt immer per Code dazu. <button type="button" class="btn btn-sm" data-act="rz-toggle-all">Alle zu-/aufklappen</button></p></div>';
        foreach (RZ_18_KEYS as $k => [$kd, $kb, $ic, $ti]) {
            if ($kd !== $d || $kb !== $b) continue;
            $t = (string)($texts[$k] ?? '');
            echo '<div class="panel sz-m rz-card"><details open class="rz-sec"><summary><span aria-hidden="true">' . e($ic) . '</span> ' . e($ti) . ' <span class="rz-key">' . e($k) . '</span>' . ($t === '' ? ' <span class="badge">Platzhalter</span>' : '') . '</summary>'
                . '<label class="field" for="rz18-' . e($k) . '">Text</label><textarea id="rz18-' . e($k) . '" name="t[' . e($k) . ']" rows="3" maxlength="' . RZ_MAX_TEXT . '" data-rz-grow placeholder="' . e(rz18_placeholder($k)) . '">' . e($t) . '</textarea></details></div>';
        }
        echo '<div class="panel sz-xl rz-save"><p>' . rz_step_html($me) . ' <button class="btn btn-gold" name="action" value="rz18_form">Speichern</button></p></div>';
        return;
    }
    $set = rz_set($d, 'sfw');
    echo '<div class="panel sz-xl rz-listpanel"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Regeln (<span data-rz-count>' . count($set['items']) . '</span>)</span>'
        . '<button type="button" class="btn btn-sm" data-act="rz-compact" aria-pressed="false">☰ Nur Titel zeigen</button></div>'
        . '<p class="muted small">' . ($d === 'allgemein' ? 'Gilt für alle Dienste und steht überall zuerst. ' : 'Kommt bei ' . e(RZ_DIENSTE[$d][1]) . ' nach dem allgemeinen Teil. ') . 'Reihenfolge mit ↑ ↓ ändern. Gespeichert wird erst mit „Speichern“ (neue Fassung).</p>'
        . '<span class="muted small" data-rz-status role="status" aria-live="polite"></span></div>';
    foreach (array_values($set['items']) as $i => $it) echo rz_rule_card($d, $i, $it, $i + 1);
    echo '<template data-rz-tpl>' . rz_rule_card($d, '__i__', ['key' => '', 'icon' => '', 'titel' => '', 'text' => '', 'hint' => ''], 0) . '</template>'
        . '<div class="panel sz-xl" data-rz-anchor><button type="button" class="btn" data-act="rz-add">＋ Regel hinzufügen</button></div>'
        . '<div class="panel sz-xl rz-save"><label class="field" for="rz-' . e($d) . '-n">Notiz zur Fassung (optional)</label><input type="text" id="rz-' . e($d) . '-n" name="notiz" maxlength="200" autocomplete="off">'
        . '<p><button class="btn btn-gold" name="action" value="rze_save">Speichern (neue Fassung)</button></p></div>';
}
