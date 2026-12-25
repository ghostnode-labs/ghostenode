<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 – Einstieg (Etappe E0). Logik und Tor: inc/modules/ghost18.php (g18_gate – EIN Tor für alles 18+ dieser Funktion).
 *   GET  ?dict=1        Wörterbuch der Seiten hinter dem Tor als JS (nur mit bestandenem Tor, sonst 403 ohne Inhalt)
 *   GET  ?s=<bereich>   Seite hinter dem Tor (Seitenleiste, Bereich); ohne Tor nur eine neutrale Karte (403) bzw. der Opt-in (Konto-Tor ok)
 *   GET  ?gwm=<id>      Community-Bild der Ansicht „Beiträge“ (?s=beitraege&c=<Blättermarke>): volles Tor je Abruf, sonst 404 ohne Inhalt
 *   POST act=g18f_…      Ansicht „Beiträge“ (inc/modules/ghost18feed.php: Filter, Bilder zeigen, Freigaben, Melden, Ausblenden, Schalter)
 *   POST act=g18_optin  einschalten (Konto-Tor + Volljährigkeit bestätigt)          act=g18_optout  ausschalten (geht immer, löscht Einwilligungen)
 *        act=g18_consent Einwilligung geben (volles Tor)                              act=g18_revoke  Einwilligung widerrufen (geht immer)
 *        act=g18_consent_all  Einwilligungen auf EINER Seite (?s=einwilligungen): all=1 → alle aufgeführten, sonst genau die angehakten f[] (volles Tor, nichts vorausgewählt), nichts wird widerrufen
 *        act=g18_toys_cfg  E4 Spielzeug: Brücke (host, port, auto – nur Loopback) bzw. Höchststärke (max) – volles Tor
 *        act=g18k_optin  Abgleich mit einer bekannten Person erlauben/zurücknehmen (E3)   act=g18p_fields  Feld-Freigabe des Ghost18Profils (E3)
 *        act=g18v_wipe   ganzen Tresor löschen (E2, geht immer – Haken + „LÖSCHEN“); Tresor lesen/schreiben/exportieren: g18api.php
 *        act=g18_tlang   Textfassung „de Sexuel“ wählen (v=sex, volles Tor) bzw. zurück auf normales Deutsch (v=de, geht immer) – je Konto gemerkt (user_kv)
 *        act=g18_tg_unlock (hours) | g18_tg_end | g18_tg_groups  🔞 *** Telegram 18+ (inc/modules/telegram18.php): Freischaltung (volles Tor), beenden (geht immer),
 *                            Gruppen-Namen/Einladungs-Links (Besitzerin/RootAdmin, volles Tor)
 *        act=g18_texts_preview|g18_texts_save  Texte der Besitzerin (Tor + Besitzerin; Speichern mit Passwort + 2FA bzw. eigenem GhostVPN-Gerät);
 *                            g = Seite/Gruppe des Editors (G18_TEXT_GROUPS) – nur für Auftrag und Ansicht, das JSON bestimmt, was gespeichert wird
 *   Übersicht (?s=overview) und 18+-Zentrale (?s=zentrale) zeigen weitere 🔞-Bereiche nur, wenn deren EIGENES Tor offen ist (g18_more_areas).
 *   Spielzeug-Seiten (G18T_SECTIONS) bekommen eine eigene CSP, die zusätzlich genau die gewählte Loopback-Adresse für WebSocket erlaubt (g18t_csp).
 *   Jede POST-Anfrage: angemeldet + CSRF + eigene Herkunft (guard_post). Jede Antwort: no-store, noindex, kein Referrer nach außen (same-origin – sonst „Origin: null“ bei Formularen), eigene CSP ohne Inline-Skripte.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/ghost18.php';

ip_block_check();
g18_headers();
auth_require_setup();
g18_headers();   // nach auth_require_setup erneut (falls dort Kopfzeilen gesetzt wurden) – die strengen gelten
$me = current_user();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
header('Content-Type: text/html; charset=utf-8');

if ($method === 'POST') {
    guard_post();   // angemeldet + CSRF + eigene Herkunft, sonst 403
    $act = (string)($_POST['act'] ?? '');
    $s = (string)($_POST['s'] ?? '');
    $back = 'g18.php' . (isset(G18_SECTIONS[$s]) ? '?s=' . rawurlencode($s) : '');
    $tg = (string)($_POST['g'] ?? ''); $texte = 'g18.php?s=texte' . (isset(G18_TEXT_GROUPS[$tg]) ? '&g=' . rawurlencode($tg) : '');
    if (g18f_accepts($me, $act)) { header('Location: ' . g18f_post($me, $act, $_POST), true, 303); exit; }
    try {
        switch ($act) {
            case 'g18_optin':   g18_optin_set($me, true, ($_POST['adult_ok'] ?? '') === '1'); $back = 'g18.php?s=' . G18_CONSENT_PAGE; break;
            case 'g18_optout':  g18_optin_set($me, false); try { require_once __DIR__ . '/inc/modules/telegram18.php'; t18_unlock_end($me, 'Ghost18 ausgeschaltet'); } catch (Throwable $e) { /* Ausschalten geht immer */ } $back = g18f_has_share($me) ? 'g18.php' : 'index.php'; break;   // bestehende Freigaben bleiben – die Opt-in-Seite sagt das
            case 'g18_consent': g18_consent_set($me, $s, true); break;
            case 'g18_revoke':  g18_consent_set($me, $s, false); break;
            case 'g18_consent_all':   // Einwilligungen auf EINER Seite: genau die angehakten (volles Tor) – zurück zur Funktion, von der man kam
                $done = g18_consent_set_many($me, ($_POST['all'] ?? '') === '1' ? g18_consent_features() : (is_array($_POST['f'] ?? null) ? $_POST['f'] : []));   // „Allem zustimmen“ = aktive Wahl für alle aufgeführten; Haken nie vorausgewählt (EuGH C-673/17 Planet49)
                $_SESSION['g18_msg'] = $done ? 'Einwilligungen gespeichert: ' . count($done) . '.' : 'Nichts angehakt – keine Einwilligung gespeichert.';
                if (!isset(G18_SECTIONS[$s])) $back = 'g18.php';
                break;
            case 'g18_toys_cfg':   // E4: Spielzeug-Einstellungen (nur für sich selbst, volles Tor)
                $in = array_intersect_key($_POST, array_flip(['host', 'port', 'max', 'auto', 'conn']));
                g18t_cfg_set($me, $in);
                $_SESSION['g18_msg'] = 'Spielzeug-Einstellungen gespeichert.';
                $back = $s === 'zentrale' ? 'g18.php?s=zentrale#g18tz' : 'g18.php?s=toys';
                break;
            case 'g18v_wipe':   // E2: ganzen Tresor löschen – geht immer (auch bei Not-Aus / ohne Opt-in), nur mit Haken + „LÖSCHEN“
                if (empty($_POST['sure']) || mb_strtoupper(trim((string)($_POST['confirm'] ?? ''))) !== 'LÖSCHEN') throw new G18Error('Zum Löschen den Haken setzen und „LÖSCHEN“ eintippen.');
                $_SESSION['g18_msg'] = 'Tresor gelöscht (' . g18v_delete($me, []) . ' Blöcke).';
                if (g18_gate($me) !== '') $back = 'g18.php';
                break;
            case 'g18k_optin':   // E3: Abgleich mit einer bekannten Person erlauben (Tor) / zurücknehmen (geht immer)
                $peer = (int)($_POST['peer'] ?? 0);
                g18s_optin_set($me, $peer, ($_POST['on'] ?? '') === '1');
                $_SESSION['g18_msg'] = ($_POST['on'] ?? '') === '1' ? 'Abgleich erlaubt – sichtbar, sobald die andere Person auch zustimmt.' : 'Abgleich zurückgenommen.';
                $back = 'g18.php?s=profil' . (($_POST['back'] ?? '') === 'p' && $peer > 0 ? '&p=' . $peer : '');
                break;
            case 'g18p_fields':  // E3: Feld-Freigabe des Ghost18Profils
                g18s_fields_set($me, is_array($_POST['f'] ?? null) ? $_POST['f'] : []);
                $_SESSION['g18_msg'] = 'Freigabe gespeichert.';
                break;
            case 'g18_tlang':   // Textfassung „de Sexuel“ (nur Ghost18-Seiten) – an: volles Tor; aus: geht immer
                g18_tlang_set($me, (string)($_POST['v'] ?? ''));
                if ($s === 'texte' || $s === G18_CONSENT_PAGE) $back = 'g18.php?s=' . $s;
                break;
            case 'g18_tg_unlock':   // 🔞 *** Telegram 18+: Freischaltung für X Stunden (volles Tor, frisch geprüft; kein Not-Aus; Telegram verknüpft)
                require_once __DIR__ . '/inc/modules/telegram18.php';
                $until = t18_unlock_start($me, (int)($_POST['hours'] ?? T18_DEFAULT_HOURS));
                $_SESSION['g18_msg'] = 'Freigeschaltet bis ' . date('H:i', $until) . ' Uhr.';
                $back = 'g18.php?s=zentrale#g18tg';
                break;
            case 'g18_tg_end':   // Freischaltung beenden – geht immer (Schutz steigt)
                require_once __DIR__ . '/inc/modules/telegram18.php';
                $_SESSION['g18_msg'] = t18_unlock_end($me) ? 'Freischaltung beendet – der Bot entfernt dich aus den Gruppen.' : 'Keine aktive Freischaltung.';
                $back = g18_gate($me) === '' ? 'g18.php?s=zentrale#g18tg' : 'g18.php';
                break;
            case 'g18_tg_groups':   // Namen/Einladungs-Links der Gruppen (Besitzerin/RootAdmin, volles Tor)
                require_once __DIR__ . '/inc/modules/telegram18.php';
                t18_groups_set($me, $_POST);
                $_SESSION['g18_msg'] = 'Telegram-Gruppen gespeichert.';
                $back = 'g18.php?s=zentrale#g18tg';
                break;
            case 'g18_texts_preview':
            case 'g18_texts_save':
                if (!acc18_is_owner($me) || g18_gate($me) !== '') throw new G18Error('Nur die Besitzerin darf diese Texte ändern.');
                $json = (string)($_POST['json'] ?? '');
                $p = g18_text_parse($json);
                if ($act === 'g18_texts_save') {
                    if ($p['errors']) { $_SESSION['g18_preview'] = $p + ['json' => mb_substr($json, 0, 100000)]; throw new G18Error('Nicht gespeichert – bitte die Fehler in der Vorschau beheben.'); }
                    g18_text_save($me, $_POST, $p['texts']);
                    $_SESSION['g18_msg'] = 'Texte gespeichert.';
                } else $_SESSION['g18_preview'] = $p + ['json' => mb_substr($json, 0, 100000)];
                $back = $texte;
                break;
            default: throw new G18Error('Unbekannte Aktion.');
        }
    } catch (G18Error $e) {
        if ($act === 'g18_toys_cfg' && g18_gate($me) === '') $_SESSION['g18_msg'] = $e->getMessage();
        elseif (str_starts_with($act, 'g18_texts')) { $_SESSION['g18_msg'] = $e->getMessage(); $back = $texte; }
        elseif ($act === 'g18v_wipe' || (in_array($act, ['g18k_optin', 'g18p_fields', 'g18_consent_all', 'g18_tg_unlock', 'g18_tg_groups'], true) && g18_gate($me) === '')) { $_SESSION['g18_msg'] = $e->getMessage(); if (str_starts_with($act, 'g18_tg_')) $back = 'g18.php?s=zentrale#g18tg'; }
        else {
            $why = g18_gate_base($me);
            $box = g18f_exit_box($me);
            g18_hidden_exit($me, $why, $box);
            http_response_code(403);
            echo $act === 'g18_optin' && $why === '' ? g18_render_optin($e->getMessage()) : g18_render_neutral($why === '' ? 'einwilligung' : $why, $me ? g18_optin_on((int)$me['id']) : false, $box);
            exit;
        }
    }
    header('Location: ' . $back, true, 303);
    exit;
}
if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }

// Wörterbuch der Seiten hinter dem Tor (inc/data/ghost18.tsv) – nur mit bestandenem Tor, sonst leer + 403 (nie im öffentlichen site-dict.js)
if (isset($_GET['dict'])) {
    header('Content-Type: application/javascript; charset=utf-8');
    if (!$me || g18_gate($me) !== '') { http_response_code(403); echo "/* - */\n"; exit; }
    echo g18_dict_js();
    exit;
}
// Community-Bilder der Ansicht „Beiträge“ – jede Ablehnung ist dieselbe leere 404 (nie eine Warn- oder Sperrseite)
if (isset($_GET['gwm'])) {
    require_once __DIR__ . '/inc/modules/nexuswarn.php';
    if (nw_rate_over('g18f-img|' . client_ip(), 600)) { http_response_code(429); header('Retry-After: 30'); exit; }
    [$code, $head, $body] = g18f_media_response($me, is_string($_GET['gwm']) ? $_GET['gwm'] : '');
    http_response_code($code);
    foreach ($head as $hh) header($hh, true);
    if ($method !== 'HEAD') echo $body;
    exit;
}
require_once __DIR__ . '/inc/modules/hebel18.php';
if (!$me) { hb18_warn_exit($me, 'g18.php'); header('Location: admin.php?next=' . urlencode('g18.php'), true, 302); exit; }   // 🔞 Stufe 3: Gäste bekommen die Warnseite (kein Inhalt)
$why = g18_gate($me);
$box = $why === '' ? '' : g18f_exit_box($me);
if (in_array($why, ['recht', 'alter'], true) && $box === '' && !g18_optin_on((int)$me['id'])) hb18_warn_exit($me, 'g18.php');   // ohne Altersprüfung → Seite „403 · 18+“; wer noch etwas zurücknehmen kann, bekommt weiter die neutrale Karte
if ($why === 'optin') { echo g18_render_optin('', $box); exit; }
if ($why !== '') {
    if (!in_array($why, ['login', 'vorschau'], true)) g18_log('Zugang verweigert', $me, $why, 'warn');
    g18_hidden_exit($me, $why, $box);
    http_response_code(403);
    echo g18_render_neutral($why, g18_optin_on((int)$me['id']), $box);
    exit;
}
$msg = (string)($_SESSION['g18_msg'] ?? ''); unset($_SESSION['g18_msg']);
$preview = isset($_SESSION['g18_preview']) && is_array($_SESSION['g18_preview']) ? $_SESSION['g18_preview'] : null; unset($_SESSION['g18_preview']);
$owner = acc18_is_owner($me);
// E4: Spielzeug-Seiten dürfen sich (nur) mit der eigenen Intiface-Brücke verbinden – genau die gewählte Loopback-Adresse, sonst nirgends
if (g18t_is((string)($_GET['s'] ?? '')) && !headers_sent()) header('Content-Security-Policy: ' . g18t_csp(g18t_cfg((int)$me['id'])), true);
// Ansicht Beiträge: nur dort dürfen Bilder auch von GhostSocials kommen
if ((string)($_GET['s'] ?? '') === GWF_SECTION && !headers_sent() && ($csp = g18f_csp($me)) !== '') header('Content-Security-Policy: ' . $csp, true);
// E5: Fernsteuerung – dieselbe Loopback-Brücke plus genau der Live-Dienst (wss) der eigenen Domain
if ((string)($_GET['s'] ?? '') === 'remote' && !headers_sent()) header('Content-Security-Policy: ' . g18r_csp(g18t_cfg((int)$me['id'])), true);
echo g18_render_shell(['me' => $me, 's' => (string)($_GET['s'] ?? 'overview'), 'owner' => $owner, 'panic' => $owner && nx_panic_on(),
    'consents' => g18_consent_list((int)$me['id']), 'msg' => $msg, 'preview' => $owner ? $preview : null, 'g' => (string)($_GET['g'] ?? ''), 'p' => (int)($_GET['p'] ?? 0),
    'back' => (string)($_GET['back'] ?? ''), 'c' => is_string($_GET['c'] ?? null) ? $_GET['c'] : '']);
