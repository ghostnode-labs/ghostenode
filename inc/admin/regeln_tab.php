<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – Reiter „📜 Regeln“ (Regel-Zentrale #107, Recht rules.manage; 🔞-Teil nur die Besitzerin mit Passwort + 2FA).
 * Allgemeiner Teil + Ergänzung je Dienst (Webseite, GhostSocials, GhostPictures, GhostChat, GhostBot), Vorschau und Grenzprüfung je Ziel,
 * Fassungen (Vergleich, Zurückholen), Stand der Verteilung je Dienst, „Verteilen“ (Auftrag „regeln“ an den Root-Agent).
 * Logik + Sicherheit: inc/modules/regeln.php. Reine Darstellung im 4er-Raster (sz-*), Texte immer escaped.
 */
require_once __DIR__ . '/../modules/regeln.php';

const RZ_ADMIN_TABS = ['regeln' => ['📜', 'Regeln', 'rules.manage']];
/** Aktion → Recht (admin.php guard_post: Herkunft + Formular-Schlüssel); 🔞 prüft zusätzlich die Besitzerin + Passwort/2FA im Modul */
const RZ_ADMIN_ACTIONS = ['rz_save' => 'rules.manage', 'rz_restore' => 'rules.manage', 'rz_dist' => 'rules.manage',
    'rz18_check' => 'rules.manage', 'rz18_save' => 'rules.manage', 'rz18_form' => 'rules.manage',
    'rztr_check' => 'rules.manage', 'rztr_save' => 'rules.manage', 'rz18tr_check' => 'rules.manage', 'rz18tr_save' => 'rules.manage'];

function admin_rz_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user();
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    switch ($act) {
        case 'rz_save': return rz_save_sfw($me, (string)($in['dienst'] ?? ''), $in);
        case 'rz_restore': return rz_restore($me, (string)($in['dienst'] ?? ''), (string)($in['bereich'] ?? ''), (int)($in['version'] ?? 0), $in);
        case 'rz_dist': return rz_dist_request($me, (string)($in['ziel'] ?? ''), $in);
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
            if (!rz_may_sfw($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „📜 Regeln“ (rules.manage).');
            $t = rz_tr_parse((string)($in['json'] ?? ''), (string)($in['lang'] ?? ''), false);
            $_SESSION['rztr_draft'] = ['uid' => (int)$me['id'], 'data' => $t, 'until' => time() + 900];
            return 'Geprüft: ' . implode(', ', array_map(fn($l) => $l . ' ' . count($t[$l]), array_keys($t))) . ' – Vorschau unten, noch nicht gespeichert.';
        case 'rztr_save':
            $d = rz_tr_draft('rztr_draft', $me);
            $msg = rz_tr_save_sfw($me, (array)$d['data']);
            unset($_SESSION['rztr_draft']);
            return $msg;
        case 'rz18tr_check': // 🔞 Übersetzung prüfen → Vorschau (nur die Besitzerin, Passwort + 2FA, kein Not-Aus)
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
        . '<p>' . $extra . ' <button class="btn" name="action" value="' . e($act) . '">Prüfen & Vorschau</button></p>';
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
    return '<span class="badge ' . $cls . '">' . e(['aktuell' => '✔ aktuell', 'veraltet' => '⚠ veraltet', 'fehler' => '✖ Fehler', 'angefragt' => '⏳ angefragt', 'nie' => '– offen'][$s['state']] ?? '?') . '</span> <span class="muted small">' . e($s['text']) . '</span>';
}
/** Regel-Liste (Vorschau) */
function rz_list_html(array $items): string {
    if (!$items) return '<p class="muted small">Keine Regeln.</p>';
    $h = '<ol class="rz-list">';
    foreach ($items as $it) {
        $ph = !empty($it['placeholder']);
        $h .= '<li' . ($ph ? ' class="rz-ph"' : '') . '>' . ($it['titel'] !== '' ? '<strong>' . e(trim($it['icon'] . ' ' . $it['titel'])) . '</strong>: ' : '') . nl2br(e($it['text']), false)
            . ($it['hint'] !== '' ? ' <span class="muted">(' . e($it['hint']) . ')</span>' : '') . '</li>';
    }
    return $h . '</ol>';
}
function rz_limits_html(array $lim): string {
    if (!$lim) return '<p class="small rz-ok">✔ Grenzen eingehalten.</p>';
    $h = '<ul class="rz-lim">';
    foreach ($lim as [$k, $t]) $h .= '<li class="' . ($k === 'fehler' ? 'rz-err' : 'muted') . '">' . ($k === 'fehler' ? '✖ ' : 'ℹ ') . e($t) . '</li>';
    return $h . '</ul>';
}
/** Fassungen eines Satzes mit Vergleich zur aktiven + „zurückholen“ */
function rz_versions_html(string $dienst, string $bereich, array $active, string $extra = ''): string {
    $vs = rz_versions($dienst, $bereich, 8);
    if (!$vs) return '<p class="muted small">Noch keine gespeicherte Fassung – es gilt die Vorgabe.</p>';
    $h = '<details class="rz-ver"><summary>🕘 Fassungen (' . count($vs) . ')</summary><ul>';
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

function admin_rz_view(): void {
    $me = current_user();
    $owner = rz_is_owner($me);
    $panic = rz_panic();
    $mayDist = function_exists('sv_can_act') && sv_can_act($me);
    echo '<style>.rz-list{margin:6px 0 0 20px;padding:0}.rz-list li{margin:0 0 6px;line-height:1.5;overflow-wrap:anywhere}.rz-ph{color:var(--accent-gold);font-style:italic}'
        . '.rz-row{display:grid;grid-template-columns:3.2em minmax(0,1fr);gap:6px 10px;border:1px solid var(--border-color);border-radius:8px;padding:8px 10px;margin:8px 0}'
        . '.rz-row textarea,.rz-row input[type=text]{width:100%;box-sizing:border-box}.rz-row .rz-full{grid-column:1 / -1}.rz-err{color:var(--accent-red)}.rz-ok{color:var(--accent-green)}'
        . '.rz-lim{margin:6px 0 0 18px;padding:0}.rz-diff{white-space:pre-wrap;font-size:.8rem;max-height:240px;overflow:auto}.rz-add{color:var(--accent-green)}.rz-del{color:var(--accent-red)}'
        . '.rz-inline{display:inline;margin:0}.rz-stand td,.rz-stand th{padding:6px 8px;vertical-align:top;text-align:left}.rz-stand{width:100%;border-collapse:collapse}'
        . '.rz-stand tr{border-bottom:1px solid var(--border-color)}.rz-ver ul{margin:6px 0 0 18px;padding:0}.rz-ver li{margin:4px 0}.rz-json{width:100%;min-height:12em;font-family:var(--font-mono,monospace);font-size:.82rem}'
        . '.rz-key{font-family:var(--font-mono,monospace);font-size:.78rem;color:var(--text-muted)}</style>';
    echo '<div class="grid2">';

    // ---- Stand je Ziel + Verteilen
    echo '<div class="panel sz-xl" id="rz-stand"><div class="panel-title"><span>// 📜 Regel-Zentrale – Stand je Dienst</span><a class="small" href="regeln.php" target="_blank" rel="noopener">Regelseite ansehen ↗</a></div>'
        . '<p class="muted small">Eine Stelle für alle Regeln: allgemeiner Teil + Ergänzung je Dienst. „Verteilen“ gibt dem Server einen Auftrag (nur der Zielname, nie der Text) – der Server holt die Regeln selbst und meldet zurück. '
        . 'Webseite und GhostBot lesen immer die aktuelle Fassung. ' . ($mayDist ? '' : 'Verteilen braucht zusätzlich Server-Rechte (RootAdmin oder „System“ mit Server-Code).') . '</p>'
        . '<table class="rz-stand"><thead><tr><th scope="col">Ziel</th><th scope="col">Stand</th><th scope="col">Aktion</th></tr></thead><tbody>';
    foreach (RZ_ZIELE as $z => [$name, $r18, , $dist]) {
        if ($r18 && !$owner) continue;
        echo '<tr><th scope="row">' . e($name) . '</th><td>' . rz_badge(rz_dist_state($z)) . '</td><td>';
        if ($dist && !($r18 && $panic)) {
            echo '<form method="POST" class="rz-inline"><input type="hidden" name="tab" value="regeln"><input type="hidden" name="ziel" value="' . e($z) . '">'
                . (function_exists('sv_needs_code') && sv_needs_code('regeln', $me) ? '<input name="otp" inputmode="numeric" pattern="\d{6}" placeholder="Server-Code" aria-label="Server-Code" style="width:7em"> ' : '')
                . ($r18 && function_exists('sv_stepup_ok') && !sv_stepup_ok($me) ? sv_stepup_fields($me) . ' ' : '')
                . '<button class="btn btn-sm" name="action" value="rz_dist">📤 Verteilen</button></form>';
        } elseif ($z === 'webseite' || $z === 'webseite18' || $z === 'webseite18pp') echo '<span class="muted small">liest direkt</span>';
        elseif ($z === 'discord' || $z === 'discord18') echo '<span class="muted small">GhostBot holt über „rules.get“</span>';
        echo '</td></tr>';
    }
    echo '</tbody></table>' . (!$owner ? '<p class="muted small">🔞 18+-Regeln (GhostStrip, GhostChat-🔞-Räume, GhostBot-18+-Bereich, 18++) bearbeitet und verteilt nur die Besitzerin.</p>' : '') . '</div>';

    // ---- jugendfreie Sätze
    foreach (RZ_SFW_DIENSTE as $d) {
        [$ic, $nm, $sub] = RZ_DIENSTE[$d];
        $set = rz_set($d, 'sfw');
        echo '<form method="POST" class="panel ' . ($d === 'allgemein' ? 'sz-xl' : 'sz-m') . '" id="rz-' . e($d) . '"><input type="hidden" name="tab" value="regeln"><input type="hidden" name="dienst" value="' . e($d) . '">'
            . '<div class="panel-title"><span>// ' . e($ic . ' ' . $nm) . ($d === 'allgemein' ? '' : ' – Ergänzung') . '</span><span class="muted small">' . e($sub) . ' · ' . ($set['version'] ? 'Fassung ' . $set['version'] : 'Vorgabe') . '</span></div>'
            . '<p class="muted small">' . ($d === 'allgemein' ? 'Gilt für alle Dienste und steht überall zuerst.' : 'Kommt bei ' . e($nm) . ' nach dem allgemeinen Teil.') . ' Leere Zeilen werden entfernt. Titel kurz, Text bis ' . RZ_MAX_TEXT . ' Zeichen, Hinweis optional.</p>';
        $rows = $set['items']; $rows[] = ['icon' => '', 'titel' => '', 'text' => '', 'hint' => '']; $rows[] = ['icon' => '', 'titel' => '', 'text' => '', 'hint' => ''];
        foreach (array_slice($rows, 0, RZ_MAX_ITEMS) as $i => $it) {
            $id = 'rz-' . $d . '-' . $i;
            echo '<div class="rz-row"><div><label class="field" for="' . $id . '-i">Symbol</label><input type="text" id="' . $id . '-i" name="r_icon[' . $i . ']" maxlength="4" value="' . e($it['icon']) . '"></div>'
                . '<div><label class="field" for="' . $id . '-t">Titel ' . ($i + 1) . '</label><input type="text" id="' . $id . '-t" name="r_titel[' . $i . ']" maxlength="' . RZ_MAX_TITEL . '" value="' . e($it['titel']) . '"></div>'
                . '<div class="rz-full"><label class="field" for="' . $id . '-x">Text</label><textarea id="' . $id . '-x" name="r_text[' . $i . ']" rows="2" maxlength="' . RZ_MAX_TEXT . '">' . e($it['text']) . '</textarea></div>'
                . '<div class="rz-full"><label class="field" for="' . $id . '-h">Hinweis (optional)</label><input type="text" id="' . $id . '-h" name="r_hint[' . $i . ']" maxlength="' . RZ_MAX_HINT . '" value="' . e($it['hint']) . '"></div></div>';
        }
        echo '<label class="field" for="rz-' . e($d) . '-n">Notiz zur Fassung (optional)</label><input type="text" id="rz-' . e($d) . '-n" name="notiz" maxlength="200">'
            . '<p><button class="btn btn-gold" name="action" value="rz_save">Speichern (neue Fassung)</button></p></form>';
        echo '<div class="panel ' . ($d === 'allgemein' ? 'sz-xl' : 'sz-m') . '"><div class="panel-title"><span>// 🕘 ' . e($nm) . ' – Fassungen</span></div>' . rz_versions_html($d, 'sfw', $set['items']) . '</div>';
    }

    // ---- 🌐 Übersetzungen (jugendfrei)
    echo '<form method="POST" class="panel sz-l" id="rz-tr"><input type="hidden" name="tab" value="regeln"><div class="panel-title"><span>// 🌐 Übersetzung einfügen (JSON)</span></div>'
        . '<p class="muted small">Deutsch ist die Quelle. Übersetzungen für Englisch, Französisch und Japanisch (wie das Sprachmenü der Seite): Auftrag rechts kopieren, Ergebnis hier einfügen, prüfen, speichern. '
        . 'Fehlt eine Übersetzung, steht dort der deutsche Text. Ändert sich der deutsche Text, gilt die Übersetzung als „veraltet“ (Seite zeigt einen Hinweis, GhostSocials bekommt nur aktuelle). GhostPictures und GhostChat bleiben deutsch.</p>'
        . rz_tr_stand_html(rz_tr_stand(false))
        . rz_tr_form_html('rztr_check', 'rztr-json', 'JSON: { "allgemein.r1": {"titel": …, "text": …, "hinweis": …}, … }', '') . '</form>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// 🤖 Übersetzungs-Auftrag</span></div><p class="muted small">Enthält die aktuellen deutschen Texte und verlangt genau JSON mit festen Schlüsseln zurück.</p>'
        . rz_tr_prompts_html('rz_tr_prompt', 'Auftrag') . '</div>';
    if ($trd = rz_tr_draft('rztr_draft', $me, false)) {
        $src = rz_tr_source_sfw();
        echo '<form method="POST" class="panel sz-xl"><input type="hidden" name="tab" value="regeln"><div class="panel-title"><span>// 👁 Übersetzung – Vorschau (nicht gespeichert)</span></div>';
        foreach ((array)$trd['data'] as $l => $vals) {
            echo '<h3 class="small">' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</h3><ol class="rz-list">';
            foreach ($vals as $k => $v) echo '<li><span class="rz-key">' . e($k) . '</span> <span class="muted small">' . e(rz_line(['titel' => $src[$k]['titel'] ?? '', 'text' => $src[$k]['text'] ?? ''])) . '</span><br>'
                . ($v === null ? '<em class="muted">wird entfernt (Deutsch)</em>' : '<span lang="' . e($l) . '">' . ($v['titel'] !== '' ? '<strong>' . e($v['titel']) . '</strong>: ' : '') . nl2br(e($v['text']), false) . ($v['hinweis'] !== '' ? ' <span class="muted">(' . e($v['hinweis']) . ')</span>' : '') . '</span>') . '</li>';
            echo '</ol>';
        }
        echo '<p><button class="btn btn-gold" name="action" value="rztr_save">Übersetzung speichern</button></p></form>';
    }

    // ---- Vorschau + Grenzprüfung je Ziel
    echo '<div class="panel sz-xl" id="rz-vorschau"><div class="panel-title"><span>// 🔍 Vorschau & Grenzprüfung je Ziel</span></div>'
        . '<p class="muted small">So kommen die Regeln beim Dienst an. GhostSocials: höchstens ' . RZ_MASTODON_MAX . ' Zeichen je Regel (Rest in den Hinweis). GhostPictures/GhostStrip: höchstens '
        . RZ_PIXELFED_MAX_RULES . ' Regeln, je ' . RZ_PIXELFED_MIN . '–' . RZ_PIXELFED_MAX . ' Zeichen. Fehler sperren das Verteilen.</p>';
    foreach (RZ_ZIELE as $z => [$name, $r18]) {
        if ($r18 && (!$owner || $panic)) continue;
        $items = rz_compose($z, true);
        $real = array_values(array_filter($items, fn($it) => empty($it['placeholder'])));
        echo '<details><summary>' . e($name) . ' – ' . count($real) . ' Regeln</summary>' . rz_limits_html(rz_limits($z, $real)) . rz_list_html($items) . '</details>';
    }
    echo '</div>';

    // ---- 🔞 nur die Besitzerin
    if ($owner && $panic) echo '<div class="panel sz-xl"><div class="panel-title"><span>// 🔞 18+-Regeln</span></div><p>🔞 Not-Aus ist an – 18+-Regeln sind ausgeblendet und gesperrt.</p></div>';
    if ($owner && !$panic) rz18_view($me);
    echo '</div>';
}

/** 🔞-Teil (nur die Besitzerin, ohne Not-Aus): feste Schlüssel mit Platzhaltern, Felder, JSON einfügen → prüfen → Vorschau → speichern */
function rz18_view(array $me): void {
    $texts = rz18_texts();
    $step = function_exists('sv_stepup_ok') && sv_stepup_ok($me) ? '<span class="muted small">✔ Passwort + 2FA bestätigt (5 Minuten)</span>' : sv_stepup_fields($me);
    $draft = $_SESSION['rz18_draft'] ?? null;
    if (!is_array($draft) || (int)($draft['uid'] ?? 0) !== (int)$me['id'] || (int)($draft['until'] ?? 0) < time()) $draft = null;

    echo '<div class="panel sz-xl" id="rz18"><div class="panel-title"><span>// 🔞 18+-Regeln (nur Besitzerin)</span><a class="small" href="regeln18.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>'
        . '<p class="muted small">Feste Schlüssel – leere Texte erscheinen als Platzhalter und gehen nie an einen Dienst. Schreiben mit Grok: „🤖 Auftrag für Grok“ (DE + EN) kopieren, Ergebnis unten einfügen. '
        . 'Der Schutzsatz „' . e(RZ_18_SCHUTZ) . '“ wird immer per Code angehängt. 18+-Regeln gehen nur an GhostStrip, die 🔞-Räume von GhostChat, den 18+-Bereich von GhostBot und regeln18.php – nie an jugendfreie Ziele.</p></div>';

    // JSON einfügen
    echo '<form method="POST" class="panel sz-l"><input type="hidden" name="tab" value="regeln"><div class="panel-title"><span>// ✎ Texte bearbeiten → JSON einfügen</span></div>'
        . '<label class="field" for="rz18-json">JSON von Grok: <code>{"schlüssel": "Text", …}</code> – nur die festen Schlüssel</label>'
        . '<textarea id="rz18-json" class="rz-json" name="json" maxlength="' . RZ_MAX_JSON . '" placeholder="{&quot;a18_alter&quot;: &quot;…&quot;}"></textarea>'
        . '<p>' . $step . ' <button class="btn" name="action" value="rz18_check">Prüfen & Vorschau</button></p></form>';
    // Vorlage
    $tpl = [];
    foreach (RZ_18_KEYS as $k => $_) $tpl[$k] = $texts[$k] ?? '';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// 🧩 Schlüssel-Vorlage</span></div><p class="muted small">Aktueller Stand als JSON (zum Kopieren in Grok):</p>'
        . '<textarea class="rz-json" readonly aria-label="Vorlage">' . e(json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</textarea></div>';

    echo '<div class="panel sz-m"><div class="panel-title"><span>// 🤖 Auftrag für Grok</span></div><p class="muted small">DE + EN, alle festen Schlüssel und harte Grenzen – komplett in Grok einfügen:</p>'
        . '<textarea class="rz-json" readonly aria-label="Auftrag für Grok">' . e(rz18_prompt()) . '</textarea></div>';

    if ($draft) {
        echo '<form method="POST" class="panel sz-xl"><input type="hidden" name="tab" value="regeln"><div class="panel-title"><span>// 👁 Vorschau (nicht gespeichert)</span></div><ol class="rz-list">';
        foreach ((array)$draft['texts'] as $k => $t) {
            [, , $ic, $ti] = RZ_18_KEYS[$k];
            echo '<li><span class="rz-key">' . e($k) . '</span> <strong>' . e($ic . ' ' . $ti) . '</strong>: ' . ($t === '' ? '<span class="rz-ph">' . e(rz18_placeholder($k)) . '</span>' : nl2br(e($t), false)) . '</li>';
        }
        echo '<li><strong>🛑 ' . e(RZ_18_SCHUTZ_TITEL) . '</strong>: ' . e(RZ_18_SCHUTZ) . ' <span class="muted small">(per Code)</span></li></ol>'
            . '<p>' . $step . ' <button class="btn btn-gold" name="action" value="rz18_save">Speichern</button></p></form>';
    }

    // 🌐 Übersetzungen 18+ (gleiche Prüfung wie Deutsch: Besitzerin, Passwort + 2FA, kein Not-Aus)
    echo '<form method="POST" class="panel sz-l"><input type="hidden" name="tab" value="regeln"><div class="panel-title"><span>// 🌐 18+-Übersetzung einfügen (JSON)</span></div>'
        . '<p class="muted small">Englisch, Französisch, Japanisch – Text je fester Schlüssel; Überschriften und Schutzsatz übersetzt der Code. Fehlt eine Übersetzung, steht der deutsche Text. '
        . 'Geht nur an regeln18.php und den 18+-Bereich des GhostBot (GhostStrip und die 🔞-Räume von GhostChat bleiben deutsch).</p>'
        . rz_tr_stand_html(rz_tr_stand(true))
        . rz_tr_form_html('rz18tr_check', 'rz18tr-json', 'JSON: {"a18_alter": "…", …} oder { "en": {…}, "fr": {…}, "ja": {…} }', $step) . '</form>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// 🤖 Übersetzungs-Auftrag für Grok</span></div><p class="muted small">Mit den harten Grenzen und den aktuellen deutschen Texten:</p>'
        . rz_tr_prompts_html('rz18_prompt', 'Auftrag') . '</div>';
    if ($trd = rz_tr_draft('rz18tr_draft', $me, false)) {
        $src = rz18_tr_source();
        echo '<form method="POST" class="panel sz-xl"><input type="hidden" name="tab" value="regeln"><div class="panel-title"><span>// 👁 18+-Übersetzung – Vorschau (nicht gespeichert)</span></div>';
        foreach ((array)$trd['data'] as $l => $vals) {
            $li = array_search($l, RZ_TR_SPRACHEN, true);
            echo '<h3 class="small">' . e(RZ_SPRACHEN[$l][1] . ' ' . RZ_SPRACHEN[$l][0]) . '</h3><ol class="rz-list">';
            foreach ($vals as $k => $v) echo '<li><span class="rz-key">' . e($k) . '</span> <strong lang="' . e($l) . '">' . e(RZ_18_KEYS[$k][2] . ' ' . (RZ_18_TITEL_TR[$k][$li] ?? '')) . '</strong>: '
                . ($v === null ? '<em class="muted">wird entfernt (Deutsch)</em>' : '<span lang="' . e($l) . '">' . nl2br(e($v), false) . '</span>' . (($src[$k] ?? '') === '' ? ' <span class="muted small">(noch kein deutscher Text – erscheint erst, wenn es ihn gibt)</span>' : '')) . '</li>';
            echo '<li><strong lang="' . e($l) . '">🛑 ' . e(RZ_18_SCHUTZ_TITEL_TR[$l]) . '</strong>: <span lang="' . e($l) . '">' . e(RZ_18_SCHUTZ_TR[$l]) . '</span> <span class="muted small">(per Code)</span></li></ol>';
        }
        echo '<p>' . $step . ' <button class="btn btn-gold" name="action" value="rz18tr_save">Übersetzung speichern</button></p></form>';
    }

    // Felder je Abschnitt
    $groups = [];
    foreach (RZ_18_KEYS as $k => [$d, $b]) $groups[$d . '|' . $b][] = $k;
    foreach ($groups as $g => $keys) {
        [$d, $b] = explode('|', $g);
        $set = rz_set($d, $b);
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . e(RZ_DIENSTE[$d][0] . ' ' . RZ_DIENSTE[$d][1] . ' · ' . RZ_BEREICHE[$b]) . '</span>'
            . '<span class="muted small">' . ($set['version'] ? 'Fassung ' . $set['version'] : 'Vorgabe') . '</span></div><form method="POST"><input type="hidden" name="tab" value="regeln">'
            . ($b === '18pp' ? '<p class="muted small">18++ (Kink): Abschnitt vorbereitet – sichtbar erst mit der eigenen Rolle (wird getrennt gebaut).</p>' : '')
            . ($d === 'ghost18' ? '<p class="muted small">Ghost18 gibt es noch nicht – nur Platzhalter.</p>' : '');
        foreach ($keys as $k) {
            [, , $ic, $ti] = RZ_18_KEYS[$k];
            echo '<label class="field" for="rz18-' . e($k) . '">' . e($ic . ' ' . $ti) . ' <span class="rz-key">' . e($k) . '</span></label>'
                . '<textarea id="rz18-' . e($k) . '" name="t[' . e($k) . ']" rows="3" maxlength="' . RZ_MAX_TEXT . '" placeholder="' . e(rz18_placeholder($k)) . '">' . e($texts[$k] ?? '') . '</textarea>';
        }
        echo '<p>' . $step . ' <button class="btn btn-gold" name="action" value="rz18_form">Speichern</button></p></form>'
            . rz_versions_html($d, $b, $set['items'], function_exists('sv_stepup_ok') && sv_stepup_ok($me) ? '' : sv_stepup_fields($me)) . '</div>';
    }
}
