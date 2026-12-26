<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Interne Ansicht – Oberfläche (g18.php?s=beitraege), Formulare, Bild-Ausgabe, Schalter und die neutralen Stellen zum Zurücknehmen.
 * Eigene Umsetzung. Tore, Quellen und Freigaben: inc/modules/gwfeed.php; Melden: inc/modules/gwfmod.php. Hier keine eigenen Zugangsregeln.
 * HTML der Ansicht entsteht nur innerhalb von g18_render_shell (nach g18_gate); Bilder erst nach „Bilder zeigen“ (nur für die Sitzung gemerkt).
 */
require_once __DIR__ . '/gwfmod.php';

const G18F_URL = 'g18.php?s=beitraege';
const G18F_SRC_LABEL = ['strip' => 'GhostStrip', 'comm' => 'Community', 'social' => 'GhostSocials'];
/** Formular-Aktion „Freigaben zurücknehmen“ – steht in TWOFA_NO2FA_FREE (Schutz steigt: geht auch aus einer Anmeldung ohne 2FA) */
const G18F_REVOKE_ACT = 'g18f_revoke';
const G18F_ACTS = ['g18f_filter', 'g18f_images', 'g18f_share', G18F_REVOKE_ACT, 'g18f_hint', 'g18f_hide', 'g18f_report', 'g18f_switch'];
const G18F_REVOKED = 'Freigabe zurückgenommen – wirkt ab dem nächsten Abruf.';
const G18F_ERROR = 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.';

function g18f_on(): bool {
    try { return setting(GWF_ON_SETTING, '0') === '1'; } catch (Throwable $e) { return false; }
}

/** Eintrag in Seitenleiste bzw. Seite: Schalter an – oder die Person hat noch eine Freigabe, die sie zurücknehmen können muss */
function g18f_visible(?array $me): bool {
    if (g18f_on()) return true;
    if (empty($me['id']) || !empty($me['preview'])) return false;
    foreach (GWF_SHARE_SOURCES as $s) if (gwf_share_on((int)$me['id'], $s)) return true;
    return false;
}

/** den Schalter bedienen: nur Besitzerin und RootAdmin (nie „Ansicht als Rolle“) */
function g18f_can_switch(?array $me): bool {
    try {
        if (!$me || empty($me['id']) || !empty($me['preview'])) return false;
        return acc18_is_owner($me) || (function_exists('roles_is_superuser') && roles_is_superuser($me));
    } catch (Throwable $e) { return false; }
}

/** Schalter setzen. Einschalten nur mit offenem Ghost18-Tor, Ausschalten immer (Schutz steigt). Wirft GwfError. */
function g18f_switch(?array $me, bool $on): void {
    if (!g18f_can_switch($me) || ($on && g18_gate($me) !== '')) throw new GwfError('Kein Zugang.', 403);
    set_setting(GWF_ON_SETTING, $on ? '1' : '0');
    g18_log('Ansicht Beiträge ' . ($on ? 'eingeschaltet' : 'ausgeschaltet'), $me);
}

/** hat die Person eine Freigabe, die hier zurückzunehmen ist? (GhostStrip allein zählt nur, solange die Ansicht an ist) */
function g18f_has_share(?array $me): bool {
    if (empty($me['id'])) return false;   // auch in „Ansicht als Rolle“: nur der neutrale Zurücknehmen-Knopf, nie Inhalte
    $uid = (int)$me['id'];
    try {
        foreach (GWF_SHARE_SOURCES as $s) if (gwf_share_on($uid, $s)) return true;
        if (!g18f_on()) return false;
        gwf_deps();
        return strip_optin_on($uid);
    } catch (Throwable $e) { return false; }
}

/** gibt es irgendeine Freigabe-Zeile dieses Kontos – auch eine gerade nicht gültige (umbenannt, älterer Text)? Nicht lesbar → ja */
function g18f_any_row(int $uid): bool {
    try {
        gwf_deps(); gwf_schema(); strip_schema();
        foreach (['gwf_share', 'strip_optin'] as $t) {
            $st = site_db()->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE user_id = ?'); $st->execute([$uid]);
            $n = (int)$st->fetchColumn(); $st->closeCursor();
            if ($n > 0) return true;
        }
        return false;
    } catch (Throwable $e) { error_log('gwfeed: Freigaben – ' . get_class($e)); return true; }
}

/**
 * Gibt es diese Formular-Aktion für diese Person? Nein → g18.php antwortet wie auf jede unbekannte Aktion (kein Hinweis auf die Ansicht).
 * Mit offenem Tor und eingeschalteter Ansicht: alles Bekannte. Sonst nur, was den Schutz erhöht, und nur für Personen, die etwas freigegeben haben.
 */
function g18f_accepts(?array $me, string $act): bool {
    if (!in_array($act, G18F_ACTS, true) || empty($me['id'])) return false;
    if (!empty($me['preview'])) return $act === G18F_REVOKE_ACT && g18f_any_row((int)$me['id']);   // „Ansicht als Rolle“: nur zurücknehmen
    if ($act === 'g18f_switch') return g18f_can_switch($me);
    if (g18f_on() && g18_gate($me) === '') return true;
    return in_array($act, [G18F_REVOKE_ACT, 'g18f_hide', 'g18f_hint'], true) && g18f_any_row((int)$me['id']);
}

// ---------------------------------------------------------------- kleine Bausteine

/** Formular auf g18.php (CSRF + versteckte Felder) */
function g18f_form(string $act, array $fields, string $inner, string $cls = 'g18-inline', string $anchor = ''): string {
    $h = '<form method="post" action="g18.php' . ($anchor !== '' ? '#' . e($anchor) : '') . '" class="' . e($cls) . '">' . csrf_field()
        . '<input type="hidden" name="act" value="' . e($act) . '"><input type="hidden" name="s" value="' . e(GWF_SECTION) . '">';
    foreach ($fields as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h . $inner . '</form>';
}
function g18f_button(string $label, string $cls = '', string $attr = ''): string {
    return '<button type="submit" class="btn btn-sm' . ($cls !== '' ? ' ' . $cls : '') . '"' . $attr . '>' . e($label) . '</button>';
}
function g18f_msg_take(): string { $m = (string)($_SESSION['g18f_msg'] ?? ''); unset($_SESSION['g18f_msg']); return $m; }
function g18f_images_on(int $uid): bool { return (int)($_SESSION['g18f_show'] ?? 0) === $uid; }

// ---------------------------------------------------------------- Formulare

/** eine Formular-Aktion „g18f_…“ (CSRF und g18f_accepts prüft g18.php) → Ziel der Weiterleitung. Meldungen landen in der Sitzung. */
function g18f_post(?array $me, string $act, array $in): string {
    $in = array_filter($in, 'is_string');
    $c = gwf_cursor_make(gwf_cursor_parse((string)($in['c'] ?? '')));   // nur eine gültige Blättermarke kommt zurück in die Adresse
    $back = G18F_URL . ($c !== '' ? '&c=' . rawurlencode($c) : '');
    $src = (string)($in['src'] ?? ''); $ref = (string)($in['ref'] ?? '');
    $msg = '';
    try {
        $uid = gwf_self($me, $act === G18F_REVOKE_ACT);
        switch ($act) {
            case 'g18f_filter':
                $_SESSION['g18f_filter'] = in_array($src, GWF_SOURCES, true) ? $src : '';
                $back = G18F_URL;
                break;
            case 'g18f_images':
                if (($in['on'] ?? '') === '1') $_SESSION['g18f_show'] = $uid; else unset($_SESSION['g18f_show']);
                break;
            case 'g18f_share':
                gwf_share_set($me, $src, true, ($in['ok'] ?? '') === '1');
                $msg = 'Freigabe erteilt.';
                break;
            case G18F_REVOKE_ACT:
                if ($src === '') gwf_share_revoke_all($me); else gwf_share_set($me, $src, false);
                $msg = G18F_REVOKED;
                break;
            case 'g18f_hint':
                gwf_strip_hint_seen($me);
                break;
            case 'g18f_hide':
                gwf_own_hide($me, $src, $ref, ($in['on'] ?? '') === '1');
                $msg = ($in['on'] ?? '') === '1' ? 'Dieser Beitrag wird hier nicht mehr gezeigt.' : 'Dieser Beitrag wird wieder gezeigt.';
                break;
            case 'g18f_report':
                $msg = gwf_report($me, $src, $ref, (string)($in['reason'] ?? ''), (string)($in['note'] ?? ''));
                break;
            case 'g18f_switch':
                g18f_switch($me, ($in['on'] ?? '') === '1');
                $msg = ($in['on'] ?? '') === '1' ? 'Ansicht „Beiträge“ ist eingeschaltet.' : 'Ansicht „Beiträge“ ist ausgeschaltet.';
                $back = 'g18.php?s=zentrale#g18fsw';
                break;
            default: $msg = 'Unbekannte Aktion.';
        }
    } catch (GwfError $e) { $msg = $e->getMessage(); }
    catch (StripError $e) { $msg = $e->getMessage(); }
    catch (Throwable $e) { error_log('gwfeed: Formular – ' . get_class($e)); $msg = G18F_ERROR; }
    if ($act !== 'g18f_switch') {   // Ansicht für diese Person nicht (mehr) da: nie auf sie weiterleiten; ihre Meldung zeigt dann die Übersicht bzw. Einwilligungs-Seite
        $open = !empty($me['id']) && g18_gate($me) === ''; $there = $open && g18f_visible($me);
        if (!$there) $back = 'g18.php';
        if ($open && $msg !== '' && (!$there || (g18f_on() && !g18_consent_has((int)$me['id'], GWF_SECTION)))) { $_SESSION['g18_msg'] = $msg; $msg = ''; }
    }
    if ($msg !== '') $_SESSION['g18f_msg'] = $msg;
    return $back;
}

// ---------------------------------------------------------------- Bilder

/**
 * GET g18.php?gwm=<id> (Community-Bild) → [Status, Kopfzeilen, Inhalt]. Ohne Tor, ohne Freigabe, blockiert, unbekannt: immer dieselbe 404 ohne Inhalt.
 */
function g18f_media_response(?array $me, string $id): array {
    $none = [404, ['Content-Type: text/plain; charset=utf-8', 'Cache-Control: no-store, private, max-age=0'], ''];
    if (!$me || gwf_reason($me) !== '') return $none;
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent() && PHP_SAPI !== 'cli') session_write_close();   // Bilder laden nebeneinander
    $m = gwf_media($me, $id);
    if (!$m) return $none;
    return [200, ['Content-Type: ' . $m[0], 'Content-Length: ' . strlen($m[1]), 'Content-Disposition: inline', 'Cache-Control: no-store, private, max-age=0',
        'X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'none'; sandbox", 'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer'], $m[1]];
}

// ---------------------------------------------------------------- Ansicht

/** darf die Person gerade nicht neu freigeben? (Sperre nach entzogenen Freigaben, gwf_share_locked) – nicht prüfbar = gesperrt */
function g18f_locked(int $uid): bool {
    try { return function_exists('gwf_share_locked') && gwf_share_locked($uid); } catch (Throwable $e) { error_log('gwfeed: Freigabe-Sperre – ' . get_class($e)); return true; }
}

/** „Meine Freigaben“ (Karte). Zurücknehmen ist ein Klick; Erteilen ein Haken + ein Klick (nichts vorausgewählt). */
function g18f_shares_html(array $me, array $st, array $open, string $cursor = '', string $cls = 'sz-m'): string {
    $uid = (int)$me['id'];
    $state = gwf_share_state($me);
    $h = '<section class="panel ' . $cls . ' g18f-shares" id="g18fs" aria-labelledby="g18fsh"><h3 id="g18fsh">Meine Freigaben</h3><p class="g18-small">' . g18_text_html('beitraege_optin_hint', $st) . '</p>';
    $rows = 0;
    $locked = g18f_locked($uid);   // dann kein Erteilen mehr – Zurücknehmen bleibt
    if ($locked) $h .= '<p class="g18-msg g18f-locked">Neu freigeben kannst du gerade nicht – nur die 18+-Moderation kann es wieder erlauben.</p>';
    // GhostStrip: nur mit offener Quelle bzw. bestehender Freigabe
    if ($state['strip'] || (!$locked && in_array('strip', $open, true))) {
        $rows++;
        $h .= '<div class="g18f-share" data-g18f-src="strip"><h4>GhostStrip</h4>';
        $h .= $state['strip']
            ? '<p><span class="g18-chip ok">✔ <span>Freigabe an</span></span></p>' . g18f_form(G18F_REVOKE_ACT, ['src' => 'strip', 'c' => $cursor], g18f_button('Freigabe zurücknehmen'), 'g18-inline', 'g18fs')
            : '<p><span class="g18-chip">○ <span>Freigabe aus</span></span></p><p><a class="btn btn-sm" href="strip.php">In GhostStrip freigeben</a></p>';
        $h .= '</div>';
    }
    foreach (GWF_SHARE_SOURCES as $s) {
        $on = !empty($state[$s]);
        if (!$on && ($locked || !in_array($s, $open, true))) continue;
        $rows++;
        $h .= '<div class="g18f-share" data-g18f-src="' . e($s) . '"><h4>' . e(G18F_SRC_LABEL[$s]) . '</h4>';
        if ($on) $h .= '<p><span class="g18-chip ok">✔ <span>Freigabe an</span></span></p><p class="g18-small">' . e(gwf_share_text($s)) . '</p>'
            . g18f_form(G18F_REVOKE_ACT, ['src' => $s, 'c' => $cursor], g18f_button('Freigabe zurücknehmen'), 'g18-inline', 'g18fs');
        else $h .= '<p><span class="g18-chip">○ <span>Freigabe aus</span></span></p>' . g18f_form('g18f_share', ['src' => $s, 'c' => $cursor],
            '<label class="g18-check"><input type="checkbox" name="ok" value="1" required> <span>' . e(gwf_share_text($s)) . '</span></label><p class="g18-row">' . g18f_button('Beiträge freigeben') . '</p>', 'g18-form', 'g18fs');
        $h .= '</div>';
    }
    if (!$rows && !$locked) $h .= '<p class="g18-small">Du hast nichts freigegeben.</p>';
    // eigene „Hier nicht zeigen“ – zurückholen geht nur mit offenem Tor
    if (gwf_reason($me) === '') {
        $st2 = site_db()->prepare('SELECT src, ref, at FROM gwf_hidden WHERE author_uid = ? AND reason = ? ORDER BY at DESC, ref LIMIT 20'); $st2->execute([$uid, GWF_HIDE_SELF]);
        $hidden = $st2->fetchAll(PDO::FETCH_ASSOC);
        if ($hidden) {
            $h .= '<h4>Hier nicht gezeigt</h4><ul class="g18-list">';
            foreach ($hidden as $x) $h .= '<li><span data-no-i18n>' . e((G18F_SRC_LABEL[$x['src']] ?? $x['src']) . ' · ' . date('d.m.Y', (int)$x['at'])) . '</span> '
                . g18f_form('g18f_hide', ['src' => $x['src'], 'ref' => $x['ref'], 'on' => '0', 'c' => $cursor], g18f_button('Wieder zeigen'), 'g18-inline', 'g18fs') . '</li>';
            $h .= '</ul>';
        }
    }
    return $h . '</section>';
}

/** einmaliger Hinweis zur bestehenden GhostStrip-Freigabe (in der Ansicht) */
function g18f_hint_card(array $me): string {
    if (!g18f_on() || !gwf_strip_hint_needed($me)) return '';
    return '<section class="panel sz-xl g18f-hint" id="g18fh" role="status"><p>Deine GhostStrip-Freigabe gilt auch für „Beiträge“ im 18+-Bereich. Sehen können sie dort nur verifizierte Erwachsene (Verified 18+) mit eigener Einwilligung.</p><div class="g18-row">'
        . g18f_form('g18f_hint', [], g18f_button('Verstanden'), 'g18-inline')
        . g18f_form(G18F_REVOKE_ACT, ['src' => 'strip'], g18f_button('Freigabe zurücknehmen'), 'g18-inline') . '</div></section>';
}

/** derselbe Hinweis an der Verwaltung der GhostStrip-Freigabe (strip.php, Medien) – eigene Darstellung, weil dort andere Stile gelten */
function g18f_strip_manage_hint(int $uid, string $back): string {
    $me = function_exists('current_user') ? current_user() : null;
    if (!$me || (int)$me['id'] !== $uid || !g18f_on() || !gwf_strip_hint_needed($me)) return '';
    $h = '<div class="gs-optin-hint" role="status" style="border:1px solid currentColor;border-radius:8px;padding:10px 12px;margin:.6rem 0">'
        . '<p style="margin:0 0 8px">Deine GhostStrip-Freigabe gilt auch für „Beiträge“ im 18+-Bereich. Sehen können sie dort nur verifizierte Erwachsene (Verified 18+) mit eigener Einwilligung. Zurücknehmen kannst du sie direkt hier darüber.</p>';
    if (!function_exists('twofa_session_unproved') || !twofa_session_unproved($me))
        $h .= '<form method="post" action="strip.php">' . csrf_field() . '<input type="hidden" name="act" value="g18f_hint"><input type="hidden" name="back" value="' . ($back === 'strip' ? 'strip' : 'medien') . '">'
            . '<button type="submit" class="btn btn-sm" style="min-height:44px">Verstanden</button></form>';
    return $h . '</div>';
}

/** eine Beitrags-Karte */
function g18f_card_html(array $i, string $size, bool $show, string $cursor): string {
    $src = $i['src']; $ref = $i['ref'];
    $who = $i['name'] !== '' ? $i['name'] : $i['user'];
    $id = 'g18f-' . $src . '-' . $ref;
    $by = ' aria-describedby="' . e($id) . '-h"';   // gleichnamige Knöpfe je Karte: Vorleser nennen dazu, zu wem sie gehören
    $h = '<article class="panel ' . $size . ' g18f-post" id="' . e($id) . '" aria-labelledby="' . e($id) . '-h">'
        . '<h3 id="' . e($id) . '-h" data-no-i18n>' . e($who !== '' ? $who : G18F_SRC_LABEL[$src]) . '</h3>'
        . '<p class="g18-small g18f-meta" data-no-i18n>' . ($i['user'] !== '' ? e('@' . $i['user']) . ' · ' : '') . e(date('d.m.Y H:i', $i['at'])) . ' · ' . e(G18F_SRC_LABEL[$src]) . '</p>';
    if ($i['media']) {
        if ($show) {
            foreach ($i['media'] as $n => $m) {
                $url = $src === 'social' ? $m['url'] : ($src === 'strip' ? 'strip.php?m=' . rawurlencode($m['id']) . '&p=' . rawurlencode($ref) : 'g18.php?gwm=' . rawurlencode($m['id']));
                $alt = $m['alt'] !== '' ? $m['alt'] : 'Bild ' . ($n + 1) . ' zum Beitrag von ' . $who;
                $h .= '<img class="g18f-img" src="' . e($url) . '" alt="' . e($alt) . '"' . ($m['w'] && $m['h'] ? ' width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '"' : '')
                    . ' loading="lazy" decoding="async" referrerpolicy="no-referrer" data-no-i18n>';
            }
        } else $h .= '<div class="g18f-ph">' . g18f_form('g18f_images', ['on' => '1', 'c' => $cursor], g18f_button('Bilder zeigen', '', $by), 'g18-inline', $id) . '</div>';
    }
    if (!empty($i['video'])) $h .= '<p class="g18-small g18f-video">Video – in GhostSocials ansehen</p>';
    if ($i['text'] !== '') $h .= '<p class="g18f-text" data-no-i18n>' . e($i['text']) . '</p>';
    $h .= '<div class="g18-row g18f-actions">';
    // „Öffnen“ führt zur Quelle, die selbst wieder prüft (die Community hat keine Adresse je Beitrag)
    $h .= '<a class="btn btn-sm" rel="noreferrer"' . $by . ' href="' . e($src === 'social' ? $i['link'] : ($src === 'strip' ? 'strip.php?p=' . rawurlencode($ref) : 'nexus.php#t=community:feed')) . '">Öffnen</a>';
    if ($i['own']) $h .= g18f_form('g18f_hide', ['src' => $src, 'ref' => $ref, 'on' => '1', 'c' => $cursor], g18f_button('Hier nicht zeigen', '', $by));
    $h .= '</div>';
    if (!$i['own']) {
        $opts = '<option value="">Bitte wählen</option>';
        foreach (GWF_REPORT_REASONS as $k => $l) $opts .= '<option value="' . e($k) . '">' . e($l) . '</option>';
        $h .= '<details class="g18-details"><summary' . $by . '>Melden</summary>' . g18f_form('g18f_report', ['src' => $src, 'ref' => $ref, 'c' => $cursor],
            '<label>Grund <select name="reason" required>' . $opts . '</select></label>'
            . '<label>Notiz (freiwillig) <textarea name="note" rows="2" maxlength="' . GWF_REPORT_NOTE_MAX . '"></textarea></label>'
            . '<p class="g18-row">' . g18f_button('Meldung senden', '', $by) . '</p>', 'g18-form') . '</details>';
    }
    return $h . '</article>';
}

/** Kartenbreiten: Bild S, nur Text M; die letzten Karten füllen die Reihe auf (4 Spalten) */
function g18f_sizes(array $items): array {
    $w = array_map(fn($i) => $i['media'] ? 1 : 2, $items);
    $need = (4 - array_sum($w) % 4) % 4;
    for ($k = count($w) - 1; $k >= 0 && $need > 0; $k--) { $add = min($need, 4 - $w[$k]); $w[$k] += $add; $need -= $add; }
    return array_map(fn($n) => ['sz-s', 'sz-s', 'sz-m', 'sz-l', 'sz-xl'][$n], $w);
}

/** CSP nur für diese Seite: Bilder zusätzlich von GhostSocials (Adresse aus der Konfiguration) – '' = keine Änderung nötig */
function g18f_csp(?array $me): string {
    try {
        if (!in_array('social', gwf_sources($me), true)) return '';
        $u = rtrim(gwf_social_url(), '/');
        return preg_match('#^https://[a-z0-9.-]+$#D', $u) ? str_replace("img-src 'self' data:;", "img-src 'self' data: " . $u . ';', G18_CSP) : '';
    } catch (Throwable $e) { error_log('gwfeed: CSP – ' . get_class($e)); return ''; }
}

/** die ganze Ansicht (nur aus g18_render_shell, nach bestandenem Tor) */
function g18f_section_html(array $me, array $st, string $cursor = ''): string {
    $uid = (int)$me['id'];
    $cursor = gwf_cursor_make(gwf_cursor_parse($cursor));
    $msg = g18f_msg_take();
    $h = $msg !== '' ? '<p class="g18-msg sz-xl g18f-msg" role="status">' . e($msg) . '</p>' : '';
    $filter = in_array($_SESSION['g18f_filter'] ?? '', GWF_SOURCES, true) ? (string)$_SESSION['g18f_filter'] : '';
    $page = g18f_on() ? gwf_page($me, $filter, $cursor) : ['why' => 'aus', 'sources' => [], 'items' => [], 'next' => ''];
    if ($filter !== '' && !in_array($filter, $page['sources'], true) && $page['why'] === '') { $filter = ''; $page = gwf_page($me, '', $cursor); }
    if ($page['why'] !== '') {
        $why = $page['why'] === 'aus' ? 'Die Ansicht ist ausgeschaltet. Deine Freigaben kannst du hier zurücknehmen.' : g18_reason_text($page['why']);
        return $h . '<section class="panel sz-xl" aria-labelledby="g18fo"><h2 id="g18fo">Beiträge</h2><p>' . e($why) . '</p></section>' . g18f_shares_html($me, $st, [], '', 'sz-xl');
    }
    $show = g18f_images_on($uid);
    $h .= g18f_hint_card($me);
    // Filterzeile
    $h .= '<section class="panel sz-xl g18f-bar" aria-labelledby="g18ft"><h2 id="g18ft">' . g18_text_html('beitraege_title', $st) . '</h2><div class="g18-row">';
    $btns = '';
    foreach (array_merge([''], $page['sources']) as $s)
        $btns .= '<button type="submit" name="src" value="' . e($s) . '" class="btn btn-sm g18f-tab" aria-pressed="' . ($s === $filter ? 'true' : 'false') . '">' . e($s === '' ? 'Alle' : G18F_SRC_LABEL[$s]) . '</button> ';
    if ($page['sources']) $h .= g18f_form('g18f_filter', [], $btns, 'g18-inline g18f-filter');
    $h .= g18f_form('g18f_images', ['on' => $show ? '0' : '1', 'c' => $cursor], g18f_button($show ? 'Bilder verbergen' : 'Bilder zeigen'), 'g18-inline g18f-imgswitch') . '</div></section>';
    $h .= g18f_shares_html($me, $st, $page['sources'], $cursor);
    // Hinweis & Regeln
    $h .= '<section class="panel sz-m g18f-rules" aria-labelledby="g18fr"><h3 id="g18fr">Hinweis & Regeln</h3><div>' . g18_text_html('beitraege_intro', $st) . '</div>'
        . '<p class="g18-small">' . g18_text_html('beitraege_report_hint', $st) . '</p><div class="g18-row">'
        . (g18_rules_open($me) ? '<a class="btn btn-sm" href="regeln18.php">Regeln 18+</a>' : '')
        . '<form method="post" action="g18.php" class="g18-inline">' . csrf_field() . '<input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e(GWF_SECTION) . '">'
        . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button></form></div></section>';
    if (!$page['items']) $h .= '<section class="panel sz-xl g18f-empty"><p>' . g18_text_html('beitraege_empty', $st) . '</p></section>';
    else {
        $sizes = g18f_sizes($page['items']);
        foreach ($page['items'] as $n => $i) $h .= g18f_card_html($i, $sizes[$n], $show, $cursor);
    }
    if ($page['next'] !== '' || $cursor !== '') {
        $h .= '<nav class="panel sz-xl g18f-pager" aria-label="Blättern"><div class="g18-row">'
            . ($cursor !== '' ? '<a class="btn btn-sm" href="' . e(G18F_URL) . '">Zum Anfang</a>' : '')
            . ($page['next'] !== '' ? '<a class="btn btn-sm" rel="next" href="' . e(G18F_URL . '&c=' . rawurlencode($page['next'])) . '">Ältere Beiträge</a>' : '') . '</div></nav>';
    }
    return $h;
}

/** Karte in der 18+-Zentrale: der Schalter (nur Besitzerin/RootAdmin, sonst nichts) */
function g18f_switch_card(array $me): string {
    if (!g18f_can_switch($me)) return '';
    $on = g18f_on();
    $msg = g18f_msg_take();
    return '<section class="panel sz-xl" id="g18fsw" aria-labelledby="g18fswh"><h3 id="g18fswh">Ansicht „Beiträge“</h3>'
        . ($msg !== '' ? '<p class="g18-msg" role="status">' . e($msg) . '</p>' : '')
        . '<p><span class="g18-chip' . ($on ? ' ok"><span>Eingeschaltet' : '">○ <span>Ausgeschaltet') . '</span></span></p>'
        . '<p class="g18-small">Gemeinsame Ansicht der freigegebenen 18+-Beiträge. Nur du und RootAdmins sehen diesen Schalter. Erst einschalten, wenn der Meldeweg in der Zentrale besetzt ist.</p>'
        . g18f_form('g18f_switch', ['on' => $on ? '0' : '1'], g18f_button($on ? 'Ansicht ausschalten' : 'Ansicht einschalten'), 'g18-inline') . '</section>';
}

/** neutrale Stellen ohne 18+-Tor (Opt-in-Seite, Sperrseite): Freigaben zurücknehmen – '' für alle ohne eigene Freigabe */
function g18f_exit_box(?array $me): string {
    unset($_SESSION['g18f_show'], $_SESSION['g18f_filter']);   // Tor zu: nach dem Wiederöffnen sind Bilder wieder verborgen
    $msg = g18f_msg_take();
    if (!in_array($msg, [G18F_REVOKED, G18F_ERROR], true)) $msg = '';   // andere Meldungen gehören hinter das Tor
    $h = $msg !== '' ? '<p class="g18-msg" role="status">' . e($msg) . '</p>' : '';
    if (!g18f_has_share($me)) return $h;
    return $h . '<p class="g18-small">Deine Freigaben zum Zeigen deiner Beiträge bleiben bestehen, bis du sie zurücknimmst.</p>'
        . g18f_form(G18F_REVOKE_ACT, ['src' => ''], g18f_button('Auch meine Freigaben zurücknehmen'), 'g18-form');
}
