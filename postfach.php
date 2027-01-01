<?php
declare(strict_types=1);
/**
 * 📬 Postfach (9.6) – Mails an die eigenen Adressen; 9.7 mit eingeschaltetem Mailserver („ghostnode mail an“) auch von außen,
 * mit Spam-Ordner, Schreiben, Antworten und „Gesendet“.
 * <title>Postfach</title>
 *   postfach.php                    Posteingang, Adressen, „Alle gelesen“, „Postfach leeren“
 *   postfach.php?ordner=spam        Spam (von rspamd markiert oder selbst verschoben)
 *   postfach.php?ordner=gesendet    gesendete Mails (&gesendet=N öffnet eine)
 *   postfach.php?id=N               Lesen (wird dabei als gelesen markiert); &ansicht=html zeigt die bereinigte HTML-Fassung
 *   postfach.php?neu=1 | ?antwort=N Schreiben / Antworten (nur mit Recht mail.send, siehe mail_send_denied)
 *   postfach.php?ordner=papierkorb  Papierkorb (Löschen dort = endgültig) · ?ordner=f<ID> eigener Ordner
 *   postfach.php?ordner=programme   📱 Mail-Programm einrichten (9.6): Server, App-Passwörter, Webmail – inc/modules/mailprog.php + mailprog_view.php
 *   postfach.php?ordner=filter      ⚙ Filter: Regeln (&test=ID prüft gegen die letzten 20 Mails), Ordner, Absender sperren/erlauben, Abwesenheitsnotiz
 * Logik der Filter: inc/modules/inbox_filter.php.
 * Immer nur die eigenen Mails (inbox_get/inbox_list/mail_sent_* prüfen user_id). Logik: inc/modules/inbox.php.
 * Layout-Idee (Ordner | Liste | Lesebereich, Schnellfilter) angelehnt an Thunderbird Desktop (MPL-2.0) – nur das Konzept, eigener Code/eigenes Design.
 *   Ebenso nur als Idee übernommen: Suchbereiche des Schnellfilters, Zeilenhöhe, „nur Ordner mit Ungelesenem“, aufklappbarer Nachrichtenkopf.
 *   Raster: Ordner S | Liste L – mit offener Nachricht Ordner S | Liste S | Lesebereich M. Tastenkürzel: assets/js/postfach.js.
 *   Schnellfilter (GET): q, in[] = from|to|subject|body, nur = ungelesen|stern|anhang (siehe inbox_list_where).
 *   📮 Team-Postfächer (Rechte admin.mail.read / admin.mail.write, inc/modules/inbox.php „Team-Postfächer“): ?box=contact|info|… bzw. ?box=mein.
 *     Nur mit Recht gibt es den Umschalter; ohne Wahl öffnet die Seite das gemerkte Postfach (user_pref „pf_box“), sonst contact@.
 *     Links mit ?id/antwort/gesendet/neu ohne box (Widget, Benachrichtigung) meinen immer das eigene Postfach. Jede POST-Aktion nennt ihr
 *     Postfach (Feld „box“, fehlt = eigenes) und prüft das Recht neu (team_mail_denied + 2FA dieser Anmeldung); Schreiben nur mit admin.mail.write.
 *     Ohne Recht kein Umschalter, kein Hinweis; mit mail.webmail und eingerichtetem Webmailer (GhostMail) geht es dorthin
 *     (postfach_webmail_redirect), sonst bleibt das eigene Postfach wie bisher.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/inbox.php';
require_once __DIR__ . '/inc/modules/mailprog.php';
require_once __DIR__ . '/inc/modules/mailcow.php';   // 9.6: nach dem Umstieg auf Mailcow ist dieses Postfach die schnelle Übersicht (holt per IMAP, spiegelt gelesen/gelöscht)

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
if (!$uid) { header('Location: admin.php?next=' . urlencode('postfach.php')); exit; }

// 📮 Team-Postfächer: welches Postfach? '' = eigenes, sonst lokaler Teil (contact, info …). $owner = Nummer für die inbox_*-Funktionen.
$teamAny = team_mail_any($me);
// 🌐 ohne Team-Recht: GhostMail-Webmail (mail.<domain>) statt dieser Seite – nur wenn er eingerichtet ist und das Konto mail.webmail hat,
// sonst bleibt alles wie bisher (eigenes Postfach). Aktionen (POST) werden dann nicht ausgeführt, sondern ebenfalls dorthin geschickt.
// Ausnahme (Prüfung 2026-12-20): „📱 Mail-Programm“ (App-Passwörter anlegen/WIDERRUFEN, Ziel von mailconfig.php) und „⚙ Filter“
// (Abwesenheitsnotiz der Webseite abschalten) gibt es nur hier – die bleiben erreichbar, sonst ließe sich ein App-Passwort nie widerrufen.
$pfKeep = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ? in_array((string)($_POST['action'] ?? ''), ['apppw_create', 'apppw_revoke', 'folder_add', 'folder_rename', 'folder_delete', 'rule_save', 'rule_delete', 'rule_up', 'rule_down', 'sender_add', 'sender_del', 'vacation_save'], true)
    : in_array((string)($_GET['ordner'] ?? ''), ['programme', 'filter'], true);
$webmail = $pfKeep ? '' : postfach_webmail_redirect($me, (string)($_SERVER['HTTP_HOST'] ?? ''));
if ($webmail !== '') { header('Location: ' . $webmail, true, ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? 303 : 302); exit; }
$teamBoxes = $teamAny ? team_boxes_visible() : [];
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
/** Recht + Zwei-Faktor (Konto UND diese Anmeldung) für ein Team-Postfach → '' = ja, sonst Grund */
$teamDeny = function (string $b, bool $write = false) use ($me): string {
    if (($why = team_mail_denied($me, $b, $write)) !== '') return $why;
    if (!twofa_session_proved($me)) return 'Diese Anmeldung lief ohne zweiten Faktor – Team-Postfächer erst nach „Mein Konto → Diese Anmeldung mit 2FA bestätigen“.';
    return twofa_pk_outside_reason($me);
};
$bxRaw = $isPost ? (string)($_POST['box'] ?? '') : (string)($_GET['box'] ?? '');
$bxRaw = preg_match('/^[a-z]{2,12}$/', $bxRaw) ? $bxRaw : '';
$personalOnly = !$isPost && (isset($_GET['id']) || isset($_GET['antwort']) || isset($_GET['gesendet']) || isset($_GET['neu']) || in_array($_GET['ordner'] ?? '', ['filter', 'programme'], true));
$box = ''; $teamNote = '';
// 📮 Eigenes Postfach aus der Auswahl nehmen (Einstellung „pf_own_hide“ je Konto; Besitzerin 2026-12-26: bei ihr Standard „ausgeblendet“ – nur contact@):
// Es bleibt getrennt und privat, neue Mails dort meldet ein kleiner Hinweis mit Link. Wirkt nur, solange ein Team-Postfach wirklich lesbar ist.
$ownPref = $teamAny ? user_pref($uid, 'pf_own_hide', '') : '';
$ownHide = $teamAny && $teamBoxes && ($ownPref === '1' || ($ownPref === '' && roles_is_real_owner($me))) && $teamDeny($teamBoxes[0]) === '';
if ($teamAny) {
    $want = $bxRaw;
    if ($want === '' && !$isPost && !$personalOnly) { $want = user_pref($uid, 'pf_box', ''); if ($ownHide && $want === 'mein') $want = ''; if ($want === '') $want = in_array('contact', $teamBoxes, true) ? 'contact' : ($teamBoxes[0] ?? 'mein'); }
    if ($want !== '' && $want !== 'mein' && (in_array($want, $teamBoxes, true) || ($isPost && isset(TEAM_BOXES[$want])))) {
        if (($why = $teamDeny($want)) === '') $box = $want; else $teamNote = $why;
    }
    if (!$isPost && $bxRaw !== '' && ($bxRaw === 'mein' || $bxRaw === $box) && !($ownHide && $bxRaw === 'mein') && user_pref($uid, 'pf_box', '') !== $bxRaw && !vo_active()) user_pref_set($uid, 'pf_box', $bxRaw);   // Wahl merken
}
$owner = $box !== '' ? team_box_id($box) : $uid;
$boxAddr = $box !== '' ? team_box_address($box) : '';
$bxq = $teamAny ? 'box=' . ($box !== '' ? $box : 'mein') : '';   // nur mit Team-Recht in Links und Rücksprüngen
$url = function (string $qs = '') use ($bxq): string { $q = $bxq . ($bxq !== '' && $qs !== '' ? '&' : '') . $qs; return 'postfach.php' . ($q !== '' ? '?' . $q : ''); };

if ($isPost) {
    guard_post();
    $id = (int)($_POST['id'] ?? 0);
    $act = (string)($_POST['action'] ?? '');
    if ($bxRaw !== '' && $bxRaw !== 'mein') {   // 📮 Aktion in einem Team-Postfach: Recht für GENAU diese Aktion neu prüfen
        $write = in_array($act, ['send', 'sent_delete'], true);
        $why = isset(TEAM_BOXES[$bxRaw]) ? $teamDeny($bxRaw, $write) : 'Dieses Team-Postfach gibt es nicht.';
        if ($why !== '' || !in_array($act, ['unread', 'read', 'delete', 'star', 'unstar', 'move', 'trash_empty', 'spam', 'nospam', 'readall', 'sent_delete', 'send'], true)) {
            audit('Team-Postfach: Aktion verweigert', $bxRaw . ' · ' . preg_replace('/[^a-z_]/', '', $act) . ' · ' . ($why !== '' ? $why : 'nicht erlaubt'), 'warn');
            $_SESSION['pf_flash'] = ['err', $why !== '' ? $why : 'Diese Aktion gibt es im Team-Postfach nicht.'];
            header('Location: postfach.php?box=mein'); exit;
        }
        guard_post($write ? TEAM_PERM_WRITE : (can(TEAM_PERM_READ) ? TEAM_PERM_READ : (can(TEAM_PERM_WRITE) ? TEAM_PERM_WRITE : TEAM_PERM_ADMIN)));   // Recht + 2FA-Hebel wie andere Rechte (mail.admin: nur Lese-Aktionen)
        $box = $bxRaw; $owner = team_box_id($box); $boxAddr = team_box_address($box);
        $bxq = 'box=' . $box;
    }
    $teamLog = function (string $what, string $detail = '') use ($box, $boxAddr): void {   // 📮 Protokoll: nur Postfach + Nummer, nie Inhalte
        if ($box !== '') audit('Team-Postfach: ' . $what, ($boxAddr !== '' ? $boxAddr : $box) . ($detail !== '' ? ' · ' . $detail : ''), 'info');
    };
    $back = 'postfach.php';
    switch ($act) {
        case 'own_box':   // eigenes Postfach in der Auswahl zeigen/ausblenden (nur mit Team-Recht, nur das eigene Konto)
            if (!$teamAny) { $_SESSION['pf_flash'] = ['err', 'Unbekannte Aktion.']; break; }
            $hide = (string)($_POST['hide'] ?? '') === '1';
            user_pref_set($uid, 'pf_own_hide', $hide ? '1' : '0');
            if ($hide && user_pref($uid, 'pf_box', '') === 'mein') user_pref_delete($uid, 'pf_box');
            $_SESSION['pf_flash'] = ['ok', $hide ? 'Dein eigenes Postfach steht nicht mehr in der Auswahl. Neue Mails dort zeigt ein kleiner Hinweis.' : 'Dein eigenes Postfach steht wieder in der Auswahl.'];
            if ($hide) $bxq = '';
            break;
        case 'unread': inbox_mark($owner, $id, false); mcow_mirror_mail($owner, $id, 'unseen'); $_SESSION['pf_flash'] = ['ok', 'Als ungelesen markiert.']; break;
        case 'read':   inbox_mark($owner, $id, true); mcow_mirror_mail($owner, $id, 'seen'); $back .= '?id=' . $id; break;
        case 'delete':   // erst Papierkorb, im Papierkorb endgültig
            $row = inbox_get($owner, $id);
            if ($row && $row['trashed_at'] === null) { inbox_trash($owner, $id); mcow_mirror_mail($owner, $id, 'trash'); $teamLog('in den Papierkorb', 'Nachricht #' . $id); $_SESSION['pf_flash'] = ['ok', 'In den Papierkorb verschoben.']; }
            else { $ok = inbox_delete($owner, $id); if ($ok) $teamLog('endgültig gelöscht', 'Nachricht #' . $id); $_SESSION['pf_flash'] = $ok ? ['ok', 'Nachricht endgültig gelöscht.'] : ['err', 'Nachricht nicht gefunden.']; if ($row) $back .= '?ordner=papierkorb'; }
            break;
        case 'star': case 'unstar': inbox_star($owner, $id, $act === 'star'); $back .= '?id=' . $id; break;
        case 'move': $_SESSION['pf_flash'] = inbox_move($owner, $id, (int)($_POST['folder'] ?? 0)) ? ['ok', 'Verschoben.'] : ['err', 'Nachricht oder Ordner nicht gefunden.']; break;
        case 'trash_empty': $nT = inbox_trash_empty($owner); $teamLog('Papierkorb geleert', $nT . ' Nachricht(en)'); $_SESSION['pf_flash'] = ['ok', 'Papierkorb geleert (' . $nT . ' Nachricht(en)).']; $back .= '?ordner=papierkorb'; break;
        case 'folder_add': case 'folder_rename': case 'folder_delete': case 'rule_save': case 'rule_delete': case 'rule_up': case 'rule_down':
        case 'sender_add': case 'sender_del': case 'vacation_save':
            $back .= '?ordner=filter';
            try {
                $a = (string)$_POST['action'];
                if ($a === 'folder_add') { inbox_folder_add($uid, (string)($_POST['name'] ?? '')); $_SESSION['pf_flash'] = ['ok', 'Ordner angelegt.']; }
                elseif ($a === 'folder_rename') $_SESSION['pf_flash'] = inbox_folder_rename($uid, $id, (string)($_POST['name'] ?? '')) ? ['ok', 'Ordner umbenannt.'] : ['err', 'Ordner nicht gefunden.'];
                elseif ($a === 'folder_delete') $_SESSION['pf_flash'] = inbox_folder_delete($uid, $id) ? ['ok', 'Ordner gelöscht – seine Mails sind wieder im Posteingang.'] : ['err', 'Ordner nicht gefunden.'];
                elseif ($a === 'rule_save') { inbox_rule_save($uid, ['enabled' => !empty($_POST['enabled']), 'action' => (string)($_POST['rule_action'] ?? '')] + $_POST, $id); $_SESSION['pf_flash'] = ['ok', 'Regel gespeichert.']; }
                elseif ($a === 'rule_delete') $_SESSION['pf_flash'] = inbox_rule_delete($uid, $id) ? ['ok', 'Regel gelöscht.'] : ['err', 'Regel nicht gefunden.'];
                elseif ($a === 'rule_up' || $a === 'rule_down') inbox_rule_move($uid, $id, $a === 'rule_up' ? -1 : 1);
                elseif ($a === 'sender_add') { inbox_sender_add($uid, (string)($_POST['kind'] ?? ''), (string)($_POST['pattern'] ?? '')); $_SESSION['pf_flash'] = ['ok', 'Eingetragen.']; }
                elseif ($a === 'sender_del') $_SESSION['pf_flash'] = inbox_sender_del($uid, $id) ? ['ok', 'Eintrag entfernt.'] : ['err', 'Eintrag nicht gefunden.'];
                elseif ($a === 'vacation_save') { inbox_vacation_save($uid, !empty($_POST['enabled']), (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), (string)($_POST['date_from'] ?? ''), (string)($_POST['date_to'] ?? '')); $_SESSION['pf_flash'] = ['ok', 'Abwesenheitsnotiz gespeichert.']; }
            } catch (InboxError $e) { $_SESSION['pf_flash'] = ['err', $e->getMessage()]; }
            break;
        case 'apppw_create': case 'apppw_revoke':   // 9.6: App-Passwörter für Mail-Programme (Klartext nur dieses eine Mal, über die Sitzung an die nächste Seite)
            $back .= '?ordner=programme';
            try {
                if ($_POST['action'] === 'apppw_create') { [, $pw] = mp_pw_create($me, (string)($_POST['name'] ?? '')); $_SESSION['pf_apppw'] = mp_pw_format($pw); $_SESSION['pf_flash'] = ['ok', 'App-Passwort erstellt – es wird nur jetzt einmal angezeigt.']; }
                else $_SESSION['pf_flash'] = mp_pw_revoke($uid, $id) ? ['ok', 'App-Passwort widerrufen – Programme mit diesem Passwort kommen nicht mehr ins Postfach.'] : ['err', 'App-Passwort nicht gefunden.'];
            } catch (MailProgError $e) { $_SESSION['pf_flash'] = ['err', $e->getMessage()]; }
            break;
        case 'spam':   $ok = inbox_mark_spam($owner, $id, true); if ($ok) $teamLog('als Spam markiert', 'Nachricht #' . $id); $_SESSION['pf_flash'] = $ok ? ['ok', 'In den Spam-Ordner verschoben.'] : ['err', 'Nachricht nicht gefunden.']; break;
        case 'nospam': $_SESSION['pf_flash'] = inbox_mark_spam($owner, $id, false) ? ['ok', 'Zurück in den Posteingang verschoben.'] : ['err', 'Nachricht nicht gefunden.']; $back .= '?ordner=spam'; break;
        case 'readall': $_SESSION['pf_flash'] = ['ok', inbox_mark_all($owner) . ' Nachricht(en) als gelesen markiert.']; break;
        case 'empty':
            if (($_POST['confirm'] ?? '') !== '1') { $_SESSION['pf_flash'] = ['err', 'Bitte das Leeren bestätigen.']; break; }
            $_SESSION['pf_flash'] = ['ok', 'Postfach geleert (' . inbox_empty($uid) . ' Nachricht(en)).']; break;
        case 'sent_delete': $ok = mail_sent_delete($owner, $id); if ($ok) $teamLog('gesendete Nachricht gelöscht', 'Nr. ' . $id); $_SESSION['pf_flash'] = $ok ? ['ok', 'Gesendete Nachricht gelöscht.'] : ['err', 'Nachricht nicht gefunden.']; $back .= '?ordner=gesendet'; break;
        case 'send':
            $toRaw = (string)($_POST['to'] ?? ''); $toMax = mail_unlimited($me) ? MAIL_MAX_TO_LEN_ROOT : MAIL_MAX_TO_LEN;
            $draft = ['to' => mb_substr($toRaw, 0, $toMax), 'subject' => mb_substr((string)($_POST['subject'] ?? ''), 0, 300),
                'body' => mb_substr((string)($_POST['body'] ?? ''), 0, MAIL_MAX_BODY + 1), 'reply' => (int)($_POST['reply'] ?? 0), 'from' => mb_substr((string)($_POST['from'] ?? ''), 0, 254)];
            try {
                // nie still abschneiden: ein abgeschnittenes Feld kann eine ANDERE gültige Adresse ergeben (…@example.com → …@example.co)
                if (mb_strlen($toRaw) > $toMax) throw new InboxError('Die Empfängerliste ist zu lang (höchstens ' . $toMax . ' Zeichen).');
                mail_send($me, $draft['to'], $draft['subject'], $draft['body'], $draft['reply'], null, null, $box, $draft['from']);   // 📮 $box: Absender Team-Postfach
                unset($_SESSION['pf_draft']);
                $_SESSION['pf_flash'] = ['ok', 'Nachricht gesendet. Kommt sie nicht an, meldet sich der Mailserver hier im Posteingang.'];
                $back .= '?ordner=gesendet';
            } catch (InboxError $e) {
                $_SESSION['pf_draft'] = $draft + ['box' => $box]; $_SESSION['pf_flash'] = ['err', $e->getMessage()]; $back .= '?neu=1';
            }
            break;
        default: $_SESSION['pf_flash'] = ['err', 'Unbekannte Aktion.'];
    }
    if ($bxq !== '') $back .= (strpos($back, '?') === false ? '?' : '&') . $bxq;   // im selben Postfach bleiben
    header('Location: ' . $back); exit;
}


$msg = $_SESSION['pf_flash'] ?? null; unset($_SESSION['pf_flash']);
if (!isset($_GET['id']) && !vo_active()) mcow_pull_maybe($owner);   // 9.6: neue Mails aus Mailcow in die Übersicht holen (höchstens alle 30 s; ohne Mailcow nichts; 📮 auch contact@)
$folders = inbox_folders($owner);   // Team-Postfächer: keine eigenen Ordner
$fids = array_map(fn($f) => (int)$f['id'], $folders);
$og = (string)($_GET['ordner'] ?? '');
$folder = in_array($og, ['spam', 'gesendet', 'papierkorb'], true) || ($box === '' && $og === 'filter') || ($box === '' && $og === 'programme' && mp_enabled()) || (preg_match('/^f(\d{1,10})$/', $og, $fm) && in_array((int)$fm[1], $fids, true)) ? $og : 'eingang';
$cur = isset($_GET['id']) ? inbox_get($owner, (int)$_GET['id']) : null;
if ($cur) $folder = $cur['trashed_at'] !== null ? 'papierkorb' : ((int)$cur['spam'] === 1 ? 'spam' : ($cur['folder_id'] !== null ? 'f' . (int)$cur['folder_id'] : 'eingang'));
$lf = ['eingang' => 'inbox', 'spam' => 'spam', 'papierkorb' => 'trash'][$folder] ?? $folder;
if ($cur && $cur['read_at'] === null && !vo_active()) { inbox_mark($owner, (int)$cur['id'], true); mcow_mirror_mail($owner, (int)$cur['id'], 'seen'); $cur['read_at'] = time(); }   // „Ansicht als Rolle“: nicht als gelesen merken
$html = $cur && ($_GET['ansicht'] ?? '') === 'html' && (string)$cur['body_html_sanitized'] !== '';
$sentCur = isset($_GET['gesendet']) ? mail_sent_get($owner, (int)$_GET['gesendet']) : null;
if ($sentCur) $folder = 'gesendet';
$deny = $box !== '' ? team_send_denied($me, $box) : mail_send_denied($me);   // 📮 Team-Postfach: admin.mail.write statt mail.send
$canSend = $deny === '';
$compose = null;
if ($canSend && (isset($_GET['neu']) || isset($_GET['antwort']))) {
    $compose = ['to' => '', 'subject' => '', 'body' => '', 'reply' => 0, 'from' => ''];
    $orig = isset($_GET['antwort']) ? inbox_get($owner, (int)$_GET['antwort']) : null;
    if ($orig) {
        $compose['reply'] = (int)$orig['id'];
        $compose['from'] = strtolower((string)($orig['rcpt'] ?? ''));   // an die zweite Adresse gekommen → von dort antworten (nur, wenn sie zur Auswahl steht)
        if ($orig['kind'] !== 'bounce' && filter_var((string)$orig['from_addr'], FILTER_VALIDATE_EMAIL)) $compose['to'] = (string)$orig['from_addr'];
        $compose['subject'] = preg_match('/^\s*(re|aw)\s*:/i', (string)$orig['subject']) ? (string)$orig['subject'] : 'Re: ' . $orig['subject'];
        $q = array_slice(explode("\n", (string)$orig['body_text']), 0, 200);
        $compose['body'] = "\n\nAm " . date('d.m.Y H:i', (int)$orig['received']) . ' schrieb ' . ($orig['from_name'] !== '' ? $orig['from_name'] : $orig['from_addr']) . ":\n> " . implode("\n> ", $q);
    }
    if (isset($_GET['neu']) && is_array($_SESSION['pf_draft'] ?? null) && (string)($_SESSION['pf_draft']['box'] ?? '') === $box) $compose = $_SESSION['pf_draft'] + $compose;   // Entwurf nur im selben Postfach
    unset($_SESSION['pf_draft']);
}

// Schnellfilter (GET): q = Suchtext, in[] = Suchbereiche, nur = ungelesen | stern | anhang
$fq = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
$fin = array_values(array_intersect(array_keys(INBOX_SEARCH_IN), array_map('strval', (array)($_GET['in'] ?? []))));
if (!$fin) $fin = ['from', 'subject'];
$fnur = in_array($_GET['nur'] ?? '', ['ungelesen', 'stern', 'anhang'], true) ? (string)$_GET['nur'] : '';
$filtered = $fq !== '' || $fnur !== '';
$opt = ['q' => $fq, 'in' => $fin, 'unread' => $fnur === 'ungelesen', 'starred' => $fnur === 'stern', 'attach' => $fnur === 'anhang'];
$fqs = $filtered ? http_build_query(array_filter(['q' => $fq, 'in' => $fq !== '' && $fin !== ['from', 'subject'] ? $fin : null, 'nur' => $fnur])) : '';
$keep = $fqs !== '' ? '&amp;' . e($fqs) : '';   // Filter bleibt beim Öffnen/Schließen erhalten

$list = in_array($folder, ['gesendet', 'filter', 'programme'], true) ? [] : inbox_list($owner, 100, 0, $lf, $opt);
$hits = $filtered && !in_array($folder, ['gesendet', 'filter', 'programme'], true) ? inbox_list_count($owner, $lf, $opt) : 0;
$sent = $folder === 'gesendet' ? mail_sent_list($owner, 100) : [];
$cnt = inbox_counts($owner);
$capBytes = inbox_caps($owner)[1];
$addr = inbox_address($uid);
$main = inbox_user_address($me);
$shown = $box !== '' ? $boxAddr : (mail_enabled() ? $main : $addr);   // Adresse unten in der Ordnerleiste
$aliases = mail_enabled() ? inbox_aliases($uid) : [];
$zweit = mcow_zweit_for($me);   // zweite Adresse(n) desselben Postfachs
$senderAuswahl = $box === '' && mcow_active() ? array_keys(array_filter($zweit)) : [];
// Hinweis auf das ausgeblendete eigene Postfach: mit Mailcow führt er dorthin und zeigt die Zahl von dort (Besitzerin 2026-12-31), sonst die Übersicht hier
$ownWeb = $ownHide && $box !== '' && mcow_active() ? postfach_webmail_url($me, (string)($_SERVER['HTTP_HOST'] ?? '')) : '';
if ($ownWeb !== '' && !vo_active()) mcow_pull_maybe($uid);
$ownUnread = $ownHide && $box !== '' ? (($ownWeb !== '' ? mcow_unseen($uid) : null) ?? inbox_counts($uid)['unread']) : 0;
$teamUnread = $teamAny && $teamBoxes && $teamDeny($teamBoxes[0]) === '' ? team_unread_counts() : [];   // Zahlen erst mit 2FA (Konto + Anmeldung), sonst nichts aus den Team-Postfächern
$sentBy = [];   // 📮 „Gesendet“ im Team-Postfach: wer hat geschrieben (Anzeigename)
if ($box !== '') foreach ($sent as $r) { $sb = (int)$r['user_id']; if (!isset($sentBy[$sb])) { $su = user_load($sb); $sentBy[$sb] = $su ? user_label($su) : 'gelöschtes Konto'; } }
$unlimited = mail_unlimited($me);
$left = max(0, MAIL_DAILY_CAP - mail_sent_today($uid));
$fmtSize = fn(int $b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)ceil($b / 1024)) . ' KB';
$sender = fn(array $r) => (string)($r['from_name'] !== '' ? $r['from_name'] : ($r['from_addr'] !== '' ? $r['from_addr'] : 'Unbekannt'));
$wide = $cur || $sentCur || $compose;
$fname = []; foreach ($folders as $f) $fname['f' . (int)$f['id']] = (string)$f['name'];
$title = ['eingang' => 'Posteingang', 'spam' => 'Spam', 'papierkorb' => 'Papierkorb'][$folder] ?? ($fname[$folder] ?? 'Nachrichten');
$folderUrl = fn(string $f) => $f === 'eingang' ? $url() : $url('ordner=' . $f);
$back2 = $folderUrl($folder) . ($fqs !== '' ? (strpos($folderUrl($folder), '?') === false ? '?' : '&') . $fqs : '');

// Kopf der Zeilen: Initialen-Kreis (Farbe fest aus der Adresse, 8 Farben mit weißer Schrift ≥ 4,5:1), relatives Datum, Datumsgruppe
$initials = function (string $name, string $addr): string {
    $n = trim(preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $name) ?? '');
    $w = $n !== '' ? preg_split('/\s+/', $n) : [];
    $s = $w ? mb_substr($w[0], 0, 1) . (count($w) > 1 ? mb_substr($w[count($w) - 1], 0, 1) : '') : mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', $addr) ?: '?', 0, 1);
    return mb_strtoupper($s);
};
// 9.6: lokale Konten zeigen ihr Profilbild (inc/modules/avatar.php) – nur bei Mails, die nicht als Spam gelten ($trusted)
require_once __DIR__ . '/inc/modules/avatar.php';
$avatar = fn(string $name, string $addr, string $cls = '', bool $trusted = true) => ($trusted && ($avu = av_uid_for_mail($addr)) > 0)
    ? '<span class="pf-av pf-av-img' . ($cls !== '' ? ' ' . $cls : '') . '" aria-hidden="true">' . user_avatar_img($avu, 40, 'gn-av', '') . '</span>'
    : '<span class="pf-av pf-c' . (crc32(mb_strtolower($addr !== '' ? $addr : $name)) % 8) . ($cls !== '' ? ' ' . $cls : '') . '" aria-hidden="true">' . e($initials($name, $addr)) . '</span>';
$day0 = (int)strtotime('today');
$group = fn(int $t) => $t >= $day0 ? 'Heute' : ($t >= $day0 - 86400 ? 'Gestern' : ($t >= $day0 - 6 * 86400 ? 'Diese Woche' : 'Älter'));
$wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
$when = function (int $t) use ($day0, $wd): string {
    $s = $t >= $day0 ? date('H:i', $t) : ($t >= $day0 - 86400 ? 'Gestern' : ($t >= $day0 - 6 * 86400 ? $wd[(int)date('w', $t)] : date('d.m.y', $t)));
    return '<time datetime="' . e(date('c', $t)) . '" title="' . e(date('d.m.Y H:i', $t)) . '">' . e($s) . '</time>';
};
// Unterhaltungen: gleicher Betreff ohne Re:/AW:/Fwd:/WG: → kleine Zahl an der Zeile (nur Anzeige, keine Gruppierung der Zeilen)
$norm = fn(string $s) => mb_strtolower(trim((string)preg_replace('/^\s*(?:(?:re|aw|fwd?|wg)\s*(?:\[\d+\])?\s*:\s*)+/iu', '', $s)));
$thread = [];
foreach ($list as $r) { $k = $norm((string)$r['subject']); if ($k !== '') $thread[$k] = ($thread[$k] ?? 0) + 1; }
$pct = min(100, (int)round($cnt['bytes'] * 100 / $capBytes));
$nav = [['eingang', 'Posteingang', $cnt['unread'], true, false]];
foreach ($folders as $f) $nav[] = ['f' . (int)$f['id'], (string)$f['name'], (int)$f['unread'], true, true];
if (mail_enabled()) $nav[] = ['gesendet', 'Gesendet', 0, false, false];
$nav[] = ['spam', 'Spam', $cnt['spam'], false, false];
$nav[] = ['papierkorb', 'Papierkorb', $cnt['trash'], false, false];
if ($box === '') $nav[] = ['filter', 'Filter', 0, false, false];
if ($box === '' && mp_enabled()) $nav[] = ['programme', 'Mail-Programm', 0, false, false];
$appPw = $_SESSION['pf_apppw'] ?? null; unset($_SESSION['pf_apppw']);   // neues App-Passwort: genau einmal anzeigen
$boxIn = $box !== '' ? '<input type="hidden" name="box" value="' . e($box) . '">' : ($teamAny ? '<input type="hidden" name="box" value="mein">' : '');   // 📮 jede Aktion nennt ihr Postfach
$teamWrite = $box !== '' && team_mail_denied($me, $box, true) === '';

// Mail-Inhalte kommen von außen: keine fremden Bilder/Medien/Rahmen, Formulare nur an die eigene Seite (zusätzlich zur Bereinigung)
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; img-src 'self' data:; media-src 'none'; "
    . "font-src 'self' data: https://fonts.gstatic.com; connect-src 'self'; frame-src 'none'; form-action 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → guard_post lehnt ab; nach außen geht weiterhin nichts
header('Cache-Control: private, no-store');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Postfach · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon(); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.pf{padding:0;display:block}
.pf-wrap{box-sizing:border-box;width:100%;padding-top:24px;padding-bottom:60px}
.pf-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;align-items:start}
@media (max-width:979px){.pf-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.pf-grid{grid-template-columns:minmax(0,1fr)}}
.pf-grid>.sz-s{grid-column:span 1}.pf-grid>.sz-m{grid-column:span 2}.pf-grid>.sz-l{grid-column:span 3}.pf-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.pf-grid>.sz-l,.pf-grid>.pf-side,.pf-grid>.pf-listc{grid-column:1 / -1 !important}}
@media (max-width:519px){.pf-grid>*{grid-column:1 / -1 !important}}
/* Mauerwerk mit 2 Spalten (Fensterbreite egal): Ordner, Liste und Lesebereich je über die ganze Breite */
.pf-grid.nxm-c2>.pf-side,.pf-grid.nxm-c2>.pf-listc,.pf-grid.nxm-c2>.sz-l{grid-column:1 / -1 !important}
.pf-grid>.pf-toast{order:-3}
@media (max-width:519px){.pf-grid>.pf-reader{order:-2}}
.pf-grid.nxm-c1>.pf-reader{order:-2}
.pf-grid.nxm-c2>.pf-side,.pf-grid.nxm-c1>.pf-side{order:-1}
.pf-grid.nxm-c2:has(.pf-reader)>.pf-listc{order:1}
.pf-dens[hidden],.pf-toggle[hidden]{display:none}
.pf-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:16px 18px;min-width:0;box-sizing:border-box}
.pf-card h2{margin:0;font-size:1.05rem;color:var(--accent-gold);overflow-wrap:anywhere}
.pf-muted{color:var(--text-muted);font-size:.8rem}
.pf-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.pf-card .btn{min-height:28px;text-transform:none;letter-spacing:.02em;border-radius:6px;display:inline-flex;align-items:center;gap:6px;line-height:1.2}
.pf-card .btn-sm{padding:5px 10px;font-size:.8rem}
.pf-card a:focus-visible,.pf-card button:focus-visible,.pf-card summary:focus-visible,.pf-card input:focus-visible,.pf-card select:focus-visible,.pf-card textarea:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
/* Hinweis-Leiste */
.pf-toast{display:flex;align-items:center;gap:10px;padding:8px 14px;border-left:4px solid var(--accent-green);font-size:.9rem}
.pf-toast.err{border-left-color:var(--accent-red)}
/* Ordnerleiste */
.pf-side{display:flex;flex-direction:column;gap:14px}
.pf-side h1{margin:0;font-size:1.15rem;letter-spacing:.04em;text-transform:none;text-shadow:none;display:flex;align-items:center;gap:8px}
.pf-compose{width:100%;justify-content:center;min-height:40px !important;font-size:.9rem}
.pf-deny{margin:0;padding:8px 10px;border:1px dashed var(--border-color);border-radius:8px}
.pf-folders{list-style:none;margin:0 -6px;padding:0;display:grid;gap:2px}
.pf-folders a{display:flex;align-items:center;gap:8px;min-height:34px;padding:4px 10px;border-radius:8px;color:inherit;text-decoration:none;font-size:.9rem;overflow-wrap:anywhere}
.pf-folders a:hover{background:rgba(56,213,230,.08)}
.pf-folders a[aria-current="page"]{background:rgba(56,213,230,.14);box-shadow:inset 3px 0 0 var(--accent-cyan);font-weight:700}
.pf-n{margin-left:auto;min-width:22px;padding:1px 7px;border-radius:11px;font-size:.75rem;font-weight:700;text-align:center;background:var(--accent-cyan);color:#040609;box-sizing:border-box}
.pf-side .pf-folders .pf-n.tot{background:transparent;color:var(--text-muted);border:1px solid var(--border-color);font-weight:400}
.pf-only-unread .pf-folders li[data-zero]{display:none}
.pf-toggle{background:none;border:1px solid var(--border-color);border-radius:14px;color:var(--text-muted);font:inherit;font-size:.75rem;min-height:28px;padding:2px 10px;cursor:pointer}
.pf-toggle[aria-pressed="true"]{border-color:var(--accent-cyan);color:var(--accent-cyan)}
.pf-foot{display:grid;gap:8px;border-top:1px solid var(--border-color);padding-top:12px}
.pf-addr{display:flex;align-items:center;gap:6px;min-width:0}
.pf-addr code{flex:1;min-width:0;font-size:.8rem;padding:5px 8px;border:1px solid var(--border-color);border-radius:6px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pf-box{display:grid;gap:6px;margin:0}.pf-box label{font-size:.8rem;color:var(--text-muted)}
.pf-one{margin:0;font-weight:700;font-size:.9rem;overflow-wrap:anywhere}.pf-box-row{display:flex;gap:6px;align-items:center;min-width:0}.pf-box select{flex:1;min-width:0;font:inherit;font-size:.85rem;min-height:32px;padding:4px 8px;letter-spacing:0;border-radius:6px}
.pf-meter{height:6px;border-radius:3px;background:rgba(134,150,171,.25);overflow:hidden}.pf-meter span{display:block;height:100%;background:var(--accent-cyan);border-radius:3px}
.pf-meter.hi span{background:var(--accent-gold)}
.pf-dets{display:grid;gap:2px}.pf-grid.nxm-c2 .pf-dets{display:flex;flex-wrap:wrap;gap:4px 20px}.pf-grid.nxm-c2 .pf-dets details[open]{flex-basis:100%}
.pf-side details{font-size:.8rem}.pf-side summary{cursor:pointer;color:var(--text-muted);min-height:28px;display:flex;align-items:center;gap:6px}
.pf-side details p{margin:6px 0;color:var(--text-muted);overflow-wrap:anywhere}
.pf-keys{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;margin:6px 0 0;color:var(--text-muted)}.pf-keys dd{margin:0}
.pf-keys kbd{display:inline-block;min-width:1.4em;padding:0 5px;border:1px solid var(--border-color);border-bottom-width:2px;border-radius:4px;text-align:center;color:var(--text-color,#e2e8f0)}
.pf-acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.pf-acts form{display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
.pf-acts label{font-size:.8rem;color:var(--text-muted);display:inline-flex;gap:6px;align-items:center;min-height:28px}
/* 2 Spalten / Handy: Ordner als umbrechende Leiste */
.pf-grid.nxm-c2 .pf-folders,.pf-grid.nxm-c1 .pf-folders{display:flex;flex-wrap:wrap;gap:6px;margin:0}
.pf-grid.nxm-c2 .pf-folders a,.pf-grid.nxm-c1 .pf-folders a{border:1px solid var(--border-color);border-radius:16px}
@media (max-width:979px){.pf-folders{display:flex;flex-wrap:wrap;gap:6px;margin:0}.pf-folders a{border:1px solid var(--border-color);border-radius:16px}}
/* Liste */
.pf-lh{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 10px}.pf-lh h2{margin-right:auto}
.pf-dens{display:inline-flex;border:1px solid var(--border-color);border-radius:14px;overflow:hidden}
.pf-dens button{background:none;border:0;color:var(--text-muted);font:inherit;font-size:.75rem;min-height:28px;padding:2px 9px;cursor:pointer}
.pf-dens button+button{border-left:1px solid var(--border-color)}.pf-dens button[aria-pressed="true"]{background:rgba(56,213,230,.14);color:var(--accent-cyan)}
.pf-qf{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 8px;padding:8px;border:1px solid var(--border-color);border-radius:10px;background:rgba(4,6,9,.35)}
.pf-qf input[type=search]{flex:1 1 160px;min-width:0;width:auto;min-height:32px;padding:5px 10px;font-size:.85rem;letter-spacing:0;border-radius:6px}
.pf-chips{display:contents}
.pf-qf:not(:focus-within):not(.has-q) .pf-chips,.pf-qf:not(:focus-within):not(.has-q) .pf-scope{display:none}
.pf-scope{border:0;margin:0;padding:0;min-width:0;flex-basis:100%;display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:.75rem;color:var(--text-muted)}
.pf-chip{display:inline-flex;align-items:center;gap:4px;min-height:28px;padding:2px 10px;border:1px solid var(--border-color);border-radius:14px;background:none;color:var(--text-muted);font:inherit;font-size:.75rem;cursor:pointer;text-decoration:none;box-sizing:border-box}
.pf-chip input{position:absolute;opacity:0;width:1px;height:1px}
.pf-chip:has(input:checked),.pf-chip[aria-pressed="true"]{border-color:var(--accent-cyan);color:var(--accent-cyan);background:rgba(56,213,230,.12)}
.pf-chip:has(input:focus-visible){outline:2px solid var(--accent-cyan);outline-offset:2px}
.pf-qsep{width:1px;align-self:stretch;background:var(--border-color);margin:0 2px}
.pf-hits{margin:0 0 8px;font-size:.8rem;color:var(--text-muted);display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center}.pf-hits a{color:var(--accent-cyan)}
.pf-gh{margin:10px 0 2px;padding:0 4px;font-size:.75rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--text-muted)}
.pf-gh:first-child{margin-top:0}
.pf-list{list-style:none;margin:0;padding:0}
.pf-list a{display:grid;grid-template-columns:auto minmax(0,1fr) auto;grid-template-areas:"av from when" "av sub mk" "av pre mk";column-gap:10px;align-items:center;padding:8px 10px;margin:1px 0;border-radius:8px;border-left:3px solid transparent;color:inherit;text-decoration:none;min-height:44px;box-sizing:border-box}
.pf-list a:hover{background:rgba(56,213,230,.08)}.pf-list a.on{background:rgba(243,194,98,.10);outline:1px solid rgba(243,194,98,.4)}
.pf-list a:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:-2px}
.pf-av{grid-area:av;display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:50%;font-size:.8rem;font-weight:700;color:#fff;flex:none;letter-spacing:0;align-self:start}
.pf-av-img{overflow:hidden;background:#0b121b}.pf-av-img img{width:100%;height:100%;display:block;border-radius:50%;object-fit:cover}
.pf-c0{background:#0e6b75}.pf-c1{background:#8a5a00}.pf-c2{background:#1d5fa8}.pf-c3{background:#6b4aa0}.pf-c4{background:#2f7a3a}.pf-c5{background:#a0346a}.pf-c6{background:#5b6472}.pf-c7{background:#9a4b16}
.pf-from{grid-area:from;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.9rem}
.pf-when{grid-area:when;font-size:.75rem;color:var(--text-muted);white-space:nowrap;text-align:right}
.pf-sub{grid-area:sub;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.85rem}
.pf-pre{grid-area:pre;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.8rem;color:var(--text-muted)}
.pf-mk{grid-area:mk;display:flex;gap:4px;justify-content:flex-end;align-items:center;font-size:.8rem;white-space:nowrap}
.pf-th{font-size:.75rem;color:var(--text-muted);border:1px solid var(--border-color);border-radius:9px;padding:0 6px}
.pf-list .new .pf-from{font-weight:700;color:var(--text-color,#e2e8f0)}.pf-list .new .pf-sub{color:var(--text-color,#e2e8f0);font-weight:600}
.pf-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--accent-cyan);margin-right:6px;vertical-align:middle}
.pf-list .spam a{border-left-color:var(--accent-red);background:rgba(255,85,85,.07)}
.pf-list .spam a:hover{background:rgba(255,85,85,.12)}
/* Zeilenhöhe: Kompakt / Normal / Groß (Touch) */
.pf-d-c .pf-list a{padding:3px 8px;min-height:32px;grid-template-areas:"av from when" "av sub mk"}.pf-d-c .pf-pre{display:none}.pf-d-c .pf-av{width:24px;height:24px;font-size:.75rem}
.pf-d-l .pf-list a{padding:12px;min-height:64px}.pf-d-l .pf-av{width:40px;height:40px}
@media (pointer:coarse){.pf-list a{min-height:48px}.pf-d-c .pf-list a{min-height:44px}}
.pf-grid.nxm-c4 .pf-scroll{max-height:calc(100vh - 230px);overflow:auto;overscroll-behavior:contain;margin:0 -6px;padding:0 6px}
/* Lesebereich */
.pf-tb{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 12px;padding:0 0 10px;border-bottom:1px solid var(--border-color)}
.pf-tb form{display:inline-flex;gap:6px;align-items:center;margin:0}
.pf-tb select{font:inherit;font-size:.8rem;min-height:30px;padding:3px 6px;width:auto;letter-spacing:0;border-radius:6px}
.pf-subjrow{display:flex;gap:10px;align-items:flex-start;margin:0 0 10px}.pf-subjrow h2{flex:1;min-width:0;font-size:1.2rem;margin:0}.pf-subjrow .btn{flex:none}
.pf-hd{display:grid;grid-template-columns:auto minmax(0,1fr) auto;grid-template-areas:"av nm tm" "av ad tm";gap:0 12px;align-items:center;margin:0 0 6px}
.pf-hd .pf-av{width:40px;height:40px;font-size:.9rem}
.pf-hd b{grid-area:nm;overflow-wrap:anywhere}.pf-hd .pf-muted{grid-area:ad;overflow-wrap:anywhere}.pf-hd time{grid-area:tm;font-size:.8rem;color:var(--text-muted);white-space:nowrap;align-self:start}
.pf-more{margin:0 0 12px;font-size:.8rem}.pf-more summary{cursor:pointer;color:var(--text-muted);min-height:28px;display:inline-flex;align-items:center}
.pf-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:6px 0 0;font-size:.85rem}.pf-dl dt{color:var(--text-muted)}.pf-dl dd{margin:0;overflow-wrap:anywhere}
.pf-body{white-space:pre-wrap;overflow-wrap:anywhere;font-size:.95rem;line-height:1.55;padding:14px 16px;border:1px solid var(--border-color);border-radius:8px;max-height:70vh;overflow:auto;background:rgba(4,6,9,.35)}
.pf-html{white-space:normal}.pf-html a{color:var(--accent-cyan)}.pf-html table{border-collapse:collapse;max-width:100%}.pf-html td,.pf-html th{padding:4px 6px;vertical-align:top}
.pf-img{display:inline-block;font-size:.8rem;color:var(--text-muted);border:1px dashed var(--border-color);border-radius:4px;padding:1px 6px}
.pf-warn{color:var(--accent-gold);font-size:.85rem;margin:0 0 10px}
.pf-view{margin:0 0 8px;font-size:.8rem}.pf-view a{color:var(--accent-cyan)}
/* Schreiben, Filter */
.pf-form{display:grid;gap:10px}.pf-form label{display:grid;gap:4px;font-size:.85rem;color:var(--text-muted)}
.pf-form input,.pf-form textarea{width:100%;box-sizing:border-box;font:inherit;font-size:.95rem;padding:8px 10px;min-height:36px;letter-spacing:0}
.pf-form textarea{min-height:16em;resize:vertical;line-height:1.5}
.pf-form select,.pf-acts select{font:inherit;font-size:.9rem;min-height:32px;padding:4px 8px}
.pf-fv{min-width:0}
.pf-fv .pf-card h2{margin:0 0 10px}
.pf-rules{list-style:none;margin:0;padding:0;display:grid;gap:8px}.pf-rules li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:6px 10px;align-items:center;padding:8px 10px;border:1px solid var(--border-color);border-radius:8px}
.pf-rules li.off{opacity:.7}.pf-rules .pf-acts{margin:0}.pf-row2{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px}
.pf-chk{display:flex !important;grid-auto-flow:column;align-items:center;gap:8px;min-height:28px}
.pf-mp-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 14px;margin:0 0 12px;font-size:.9rem}.pf-mp-dl dt{color:var(--text-muted)}.pf-mp-dl dd{margin:0;overflow-wrap:anywhere}
.pf-mp-dl code,.pf-mp-pw code{font-size:.9rem;padding:2px 6px;border:1px solid var(--border-color);border-radius:6px}
.pf-mp-pw{margin:0 0 12px;padding:12px 14px;border:1px solid var(--accent-gold);border-radius:8px;background:rgba(243,194,98,.08)}
.pf-mp-pw code{display:inline-block;font-size:1.05rem;letter-spacing:.06em;user-select:all;border-color:var(--accent-gold)}
.pf-mp-list{list-style:none;margin:0 0 12px;padding:0;display:grid;gap:8px}.pf-mp-list li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 10px;align-items:center;padding:8px 10px;border:1px solid var(--border-color);border-radius:8px}
.pf-mp-list form{margin:0}
.pf-fv .pf-list a{grid-template-areas:"from when" "sub sub";grid-template-columns:minmax(0,1fr) auto}
@media (pointer:coarse){.pf-box select,.pf-card .btn,.pf-acts label,.pf-folders a,.pf-chip,.pf-dens button,.pf-toggle,.pf-side summary,.pf-more summary{min-height:44px}}
@media (prefers-reduced-motion:reduce){.pf-scroll{scroll-behavior:auto}}
@media (prefers-contrast:more){.pf-muted,.pf-pre,.pf-when,.pf-gh{color:var(--text-color,#e2e8f0)}.pf-chip,.pf-folders a{border-color:currentColor}}
</style></head><body class="pf">
<main class="wrapper pf-wrap" id="main">
<div class="pf-grid nx-masonry">
<?php if ($msg): ?><div class="pf-card sz-xl pf-toast<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><span aria-hidden="true"><?php echo gn_ui($msg[0] === 'err' ? 'warnung' : 'haken'); ?></span><span><?php echo e($msg[1]); ?></span></div><?php endif; ?>
<section class="pf-side pf-card sz-s" aria-labelledby="pf-h1" id="pf-side">
    <h1 id="pf-h1">Postfach</h1>
    <?php if ($teamAny): ?>
    <form method="GET" action="postfach.php" class="pf-box" aria-label="Postfach wählen">
        <?php if ($ownHide && $box !== '' && count($teamBoxes) === 1): ?><p class="pf-one" data-pf-one data-no-i18n><?php echo e($boxAddr); ?></p>
        <?php else: ?>
        <label for="pf-box">Postfach</label>
        <div class="pf-box-row"><select name="box" id="pf-box" data-pf-box>
            <?php foreach ($teamBoxes as $b): $ba = team_box_address($b); $bu = (int)($teamUnread[$b] ?? 0); ?><option value="<?php echo e($b); ?>"<?php echo $box === $b ? ' selected' : ''; ?> data-no-i18n><?php echo e($ba !== '' ? $ba : $b . '@'); ?><?php echo $bu ? ' (' . $bu . ')' : ''; ?></option><?php endforeach; ?>
            <?php if (!$ownHide || $box === ''): ?><option value="mein"<?php echo $box === '' ? ' selected' : ''; ?> data-no-i18n><?php echo e((mail_enabled() ? $main : $addr)); ?></option><?php endif; ?>
        </select><button class="btn btn-sm" type="submit" data-pf-box-go>Wechseln</button></div>
        <?php endif; ?>
        <?php if ($ownHide && $box !== '' && $ownUnread > 0): ?><p class="pf-muted" style="margin:0" data-pf-own><a href="<?php echo e($ownWeb !== '' ? $ownWeb : 'postfach.php?box=mein'); ?>"<?php echo $ownWeb !== '' ? ' rel="noreferrer"' : ''; ?>>Neue Mails in deinem eigenen Postfach</a> <span class="pf-n"><?php echo $ownUnread; ?><span class="pf-sr"> ungelesen</span></span></p><?php endif; ?>
        <?php if ($teamNote !== ''): ?><p class="pf-muted pf-deny" role="note"><?php echo e($teamNote); ?></p><?php elseif ($box !== ''): ?><p class="pf-muted" style="margin:0">Team-Postfach – alle mit dem Recht sehen denselben Stand.</p><?php endif; ?>
    </form>
    <?php endif; ?>
    <?php if (!mail_enabled() || $canSend): ?>
        <?php if (mail_enabled()): ?><a class="btn <?php echo $cur || $compose ? '' : 'btn-gold '; ?>pf-compose" href="<?php echo e($url('neu=1')); ?>"<?php echo $compose && !$compose['reply'] ? ' aria-current="page"' : ''; ?>>Verfassen</a><?php endif; ?>
    <?php elseif ($box !== '' && !$teamWrite): ?><p class="pf-muted pf-deny" data-pf-deny>Nur lesen – Schreiben und Antworten als Team braucht das Recht „admin.mail.write“.</p>
    <?php else: ?><p class="pf-muted pf-deny" data-pf-deny><?php echo e($deny); ?></p><?php endif; ?>
    <nav aria-label="Ordner" id="pf-nav">
        <ul class="pf-folders">
        <?php foreach ($nav as [$key, $label, $num, $unread, $own]): $on = $folder === $key && !($key === 'eingang' && $compose); ?>
            <li<?php echo !$on && $key !== 'eingang' && $key !== 'filter' && $key !== 'programme' && (!$unread || !$num) ? ' data-zero' : ''; ?>><a href="<?php echo e($folderUrl($key)); ?>"<?php echo $on ? ' aria-current="page"' : ''; ?><?php echo $own ? ' data-no-i18n' : ''; ?>><?php echo e($label); ?><?php if ($num): ?><span class="pf-n<?php echo $unread ? '' : ' tot'; ?>"><?php echo (int)$num; ?><span class="pf-sr"><?php echo $unread ? ' ungelesen' : ' Nachrichten'; ?></span></span><?php endif; ?></a></li>
        <?php endforeach; ?>
        </ul>
    </nav>
    <button type="button" class="pf-toggle" data-pf-folders aria-pressed="false" hidden>Nur Ordner mit Ungelesenem</button>
    <div class="pf-foot">
        <div class="pf-addr"><code data-no-i18n id="pf-addr" title="<?php echo e($shown); ?>"><?php echo e($shown); ?></code><button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($shown); ?>" aria-label="Adresse kopieren">⧉</button></div>
        <div class="pf-meter<?php echo $pct >= 80 ? ' hi' : ''; ?>" aria-hidden="true"><span style="width:<?php echo max(1, $pct); ?>%"></span></div>
        <p class="pf-muted" style="margin:0"><?php echo e($fmtSize($cnt['bytes'])); ?> von <?php echo $capBytes / 1048576; ?> MB belegt · <?php echo $cnt['n']; ?> im Posteingang</p>
        <div class="pf-dets">
        <?php if ($box !== ''): ?><details><summary>Über dieses Team-Postfach</summary>
            <p>Gemeinsames Postfach für <code data-no-i18n><?php echo e($boxAddr); ?></code>: Jede Mail kommt hier genau einmal an. Gelesen, Stern, Spam und Papierkorb gelten für alle, die Team-Postfächer lesen dürfen.</p>
            <p>Antworten gehen mit dem Absender „<?php echo e(team_display_name()); ?>“ und zählen zu deiner eigenen Tagesgrenze. Senden, Löschen, Spam und das Leeren des Papierkorbs werden protokolliert.</p>
            <p>Nachrichten werden nach <?php echo INBOX_RETENTION_DAYS; ?> Tagen gelöscht, Anhänge nie gespeichert.</p>
            <?php if ($ownHide): ?><p>Dein eigenes Postfach ist ausgeblendet und bleibt privat. <a href="postfach.php?box=mein">Eigenes Postfach öffnen</a></p>
            <form method="POST" action="postfach.php"><input type="hidden" name="action" value="own_box"><input type="hidden" name="hide" value="0"><button class="btn btn-sm">Eigenes Postfach wieder anzeigen</button></form><?php else: ?><form method="POST" action="postfach.php"><input type="hidden" name="action" value="own_box"><input type="hidden" name="hide" value="1"><button class="btn btn-sm">Eigenes Postfach ausblenden</button></form><?php endif; ?>
        </details><?php else: ?>
        <details><summary>Über dein Postfach</summary>
        <?php if (mail_enabled()): ?>
            <p>Deine E-Mail-Adresse auf diesem Server. Mails von außen und von Diensten dieses Servers (Gameserver-Panel, Mastodon …) landen hier; verdächtige Mails sortiert der Spamfilter in den Ordner „Spam“.</p>
            <?php foreach ($zweit as $za => $bereit): ?><p>Zweite Adresse dieses Postfachs<?php echo $bereit ? '' : ' (als Absender noch nicht wählbar; neue Adressen sind nach wenigen Minuten aktiv)'; ?>: <code data-no-i18n><?php echo e($za); ?></code></p><?php endforeach; ?>
            <?php if ($main !== $addr): ?><p>Feste Adresse (bleibt immer gleich, auch nach einer Namensänderung): <code data-no-i18n><?php echo e($addr); ?></code></p><?php else: ?><p>Dein Benutzername taugt nicht als E-Mail-Adresse (Umlaute, Sonderzeichen oder ein reservierter Name) – du hast die feste Adresse oben.</p><?php endif; ?>
            <?php foreach ($aliases as $a): ?><p>Alte Adresse nach Namensänderung, gilt bis <?php echo e(date('d.m.Y', (int)$a['expires'])); ?>: <code data-no-i18n><?php echo e($a['local'] . '@' . mail_domain()); ?></code></p><?php endforeach; ?>
        <?php else: ?>
            <p>Deine interne Adresse für Dienste auf diesem Server, zum Beispiel das Gameserver-Panel und Mastodon. Bestätigungen, Passwort-Links und Hinweise dieser Dienste landen hier – auch wenn du keine eigene E-Mail-Adresse hinterlegt hast. Nur Mails von Diensten dieses Servers kommen an.</p>
        <?php endif; ?>
            <p>Nachrichten werden nach <?php echo INBOX_RETENTION_DAYS; ?> Tagen gelöscht, Anhänge nie gespeichert.</p>
            <?php if (mcow_active()): ?><p>Dieses Postfach ist die schnelle Übersicht. Alle Mails mit Anhängen, Kalender und Kontakte findest du im Webmailer; Mail-Programme richtest du in der <a href="admin.php?tab=account#mailcow">Zentrale unter „Mail“</a> ein.</p><?php endif; ?>
        </details><?php endif; ?>
        <?php if ($cnt['n'] && $folder === 'eingang' && $box === ''): ?><details><summary>Aufräumen</summary>
            <form method="POST" action="postfach.php" class="pf-acts" style="margin-top:6px"><?php echo $boxIn; ?><input type="hidden" name="action" value="empty"><label><input type="checkbox" name="confirm" value="1" required> alle Nachrichten endgültig löschen</label><button class="btn btn-sm btn-danger">Postfach leeren</button></form>
        </details><?php endif; ?>
        <details><summary>Tastenkürzel</summary>
            <dl class="pf-keys">
                <dt><kbd>j</kbd> <kbd>↓</kbd></dt><dd>nächste Nachricht</dd><dt><kbd>k</kbd> <kbd>↑</kbd></dt><dd>vorige Nachricht</dd>
                <dt><kbd>Enter</kbd></dt><dd>öffnen</dd><dt><kbd>r</kbd></dt><dd>antworten</dd><dt><kbd>e</kbd> <kbd>Entf</kbd></dt><dd>löschen</dd>
                <dt><kbd>u</kbd></dt><dd>als ungelesen markieren</dd><dt><kbd>s</kbd></dt><dd>Stern an/aus</dd><dt><kbd>/</kbd></dt><dd>suchen</dd><dt><kbd>Esc</kbd></dt><dd>schließen</dd>
            </dl>
        </details>
        </div>
    </div>
</section>
<?php if ($folder === 'gesendet'): ?>
<section class="pf-listc pf-card <?php echo $wide ? 'sz-s' : 'sz-l'; ?>" aria-label="Gesendet" id="pf-listc">
    <div class="pf-lh"><h2>Gesendet</h2><span class="pf-muted"><?php echo $unlimited ? 'Als RootAdmin ohne Tageslimit.' : 'Heute noch ' . $left . ' von ' . MAIL_DAILY_CAP . ' Empfängern.'; ?></span></div>
<?php if (!$sent): ?><p class="pf-muted" style="margin:0">Noch nichts gesendet.</p><?php else: ?>
    <div class="pf-scroll"><ul class="pf-list">
    <?php foreach ($sent as $r): $to = (string)$r['to_addrs']; ?>
        <li><a href="<?php echo e($url('gesendet=' . (int)$r['id'])); ?>" data-pf-row<?php echo $sentCur && (int)$sentCur['id'] === (int)$r['id'] ? ' class="on" aria-current="true"' : ''; ?>>
            <?php echo $avatar('', (string)strtok($to, ',')); ?>
            <span class="pf-from" data-no-i18n>An: <?php echo e($to); ?></span>
            <span class="pf-when"><?php echo $when((int)$r['sent_at']); ?></span>
            <span class="pf-sub" data-no-i18n><?php echo e($r['subject'] !== '' ? $r['subject'] : '(ohne Betreff)'); ?></span>
            <?php if ($box !== ''): ?><span class="pf-pre" data-no-i18n><?= gn_ui('bearbeiten') ?> <?php echo e($sentBy[(int)$r['user_id']] ?? ''); ?></span><?php endif; ?>
            <span class="pf-mk"><?php echo $r['status'] !== 'sent' ? '<span title="nicht gesendet">' . gn_ui('warnung') . '</span><span class="pf-sr"> nicht gesendet</span>' : ''; ?></span></a></li>
    <?php endforeach; ?>
    </ul></div>
<?php endif; ?>
</section>
<?php elseif ($folder === 'filter'): ?>
<div class="pf-fv sz-l pf-grid nx-masonry" data-nxm-c4="720">
<?php require __DIR__ . '/inc/modules/inbox_filter_view.php'; ?>
</div>
<?php elseif ($folder === 'programme'): ?>
<div class="pf-fv sz-l pf-grid nx-masonry" data-nxm-c4="720">
<?php require __DIR__ . '/inc/modules/mailprog_view.php'; ?>
</div>
<?php else: ?>
<section class="pf-listc pf-card <?php echo $wide ? 'sz-s' : 'sz-l'; ?>" aria-labelledby="pf-lt" id="pf-listc">
    <div class="pf-lh"><h2 id="pf-lt" data-no-i18n><?php echo e($title); ?></h2>
        <div class="pf-dens" role="group" aria-label="Zeilenhöhe" hidden><button type="button" data-pf-dens="c" aria-pressed="false" title="Kompakt">Kompakt</button><button type="button" data-pf-dens="n" aria-pressed="true" title="Normal">Normal</button><button type="button" data-pf-dens="l" aria-pressed="false" title="Groß (Touch)">Groß</button></div>
        <?php if ($folder === 'eingang' && $cnt['unread']): ?><form method="POST" action="postfach.php" style="margin:0"><?php echo $boxIn; ?><input type="hidden" name="action" value="readall"><button class="btn btn-sm" title="Alle als gelesen markieren">✓ Alle gelesen</button></form><?php endif; ?>
    </div>
    <form method="GET" action="postfach.php" class="pf-qf<?php echo $fq !== '' ? ' has-q' : ''; ?>" role="search" aria-label="Schnellfilter">
        <?php if ($folder !== 'eingang'): ?><input type="hidden" name="ordner" value="<?php echo e($folder); ?>"><?php endif; ?>
        <?php if ($bxq !== ''): ?><input type="hidden" name="box" value="<?php echo e($box !== '' ? $box : 'mein'); ?>"><?php endif; ?>
        <label class="pf-sr" for="pf-q">Nachrichten durchsuchen</label>
        <input type="search" id="pf-q" name="q" maxlength="100" value="<?php echo e($fq); ?>" placeholder="Suchen …  ( / )" autocomplete="off" data-no-i18n>
        <button class="btn btn-sm" type="submit" data-pf-go><?php echo gn_ui('suchen'); ?><span class="pf-sr"> Suchen</span></button>
        <?php if ($fnur !== ''): ?><input type="hidden" name="nur" value="<?php echo e($fnur); ?>" data-pf-nur><?php endif; ?>
        <?php foreach (['ungelesen' => '● Ungelesen', 'stern' => 'Markiert', 'anhang' => 'Anhang'] as $k => $l): ?><button class="pf-chip" name="nur" value="<?php echo $fnur === $k ? '' : $k; ?>" aria-pressed="<?php echo $fnur === $k ? 'true' : 'false'; ?>"><?php echo $l; ?></button><?php endforeach; ?>
        <fieldset class="pf-scope"><legend class="pf-sr">Suchen in</legend><span aria-hidden="true">Suchen in:</span>
        <?php foreach (['from' => 'Absender', 'to' => 'Empfänger', 'subject' => 'Betreff', 'body' => 'Text'] as $k => $l): ?><label class="pf-chip"><input type="checkbox" name="in[]" value="<?php echo $k; ?>"<?php echo in_array($k, $fin, true) ? ' checked' : ''; ?>><?php echo $l; ?></label><?php endforeach; ?>
        </fieldset>
    </form>
    <?php if ($filtered): ?><p class="pf-hits" role="status"><span><b><?php echo $hits; ?></b> Treffer<?php echo $hits > count($list) ? ' (die neuesten ' . count($list) . ' angezeigt)' : ''; ?></span><a href="<?php echo e($folderUrl($folder)); ?>">✕ Filter zurücksetzen</a></p><?php endif; ?>
<?php if ($folder === 'papierkorb' && $list && !$filtered): ?><form method="POST" action="postfach.php" class="pf-acts" style="margin:0 0 10px"><?php echo $boxIn; ?><input type="hidden" name="action" value="trash_empty"><button class="btn btn-sm btn-danger">Papierkorb leeren</button><span class="pf-muted">Wird nach <?php echo INBOX_TRASH_DAYS; ?> Tagen automatisch geleert.</span></form><?php endif; ?>
<?php if (!$list): ?><p class="pf-muted" style="margin:0"><?php echo $filtered ? 'Keine passenden Nachrichten.' : ($folder === 'spam' ? 'Kein Spam.' : ($folder === 'papierkorb' ? 'Der Papierkorb ist leer.' : 'Noch keine Nachrichten.')); ?></p><?php else: ?>
    <?php if ($folder === 'spam'): ?><p class="pf-muted" style="margin:0 0 8px">Vom Spamfilter markiert – Links und Absender mit Vorsicht behandeln.</p><?php endif; ?>
    <div class="pf-scroll" id="pf-scroll">
    <?php $g = null; foreach ($list as $r): $isNew = $r['read_at'] === null; $gr = $group((int)$r['received']);
        if ($gr !== $g): if ($g !== null) echo '</ul>'; $g = $gr; ?><h3 class="pf-gh"><?php echo $gr; ?></h3><ul class="pf-list"><?php endif;
        $tn = $thread[$norm((string)$r['subject'])] ?? 0; $pv = trim((string)preg_replace('/\s+/u', ' ', (string)($r['preview'] ?? ''))); ?>
        <li class="<?php echo trim(($isNew ? 'new ' : '') . ((int)$r['spam'] === 1 ? 'spam' : '')); ?>"><a href="<?php echo e($url('id=' . (int)$r['id'])); ?><?php echo $keep; ?>" data-pf-row<?php echo $cur && (int)$cur['id'] === (int)$r['id'] ? ' class="on" aria-current="true"' : ''; ?>>
            <?php echo $avatar((string)$r['from_name'], (string)$r['from_addr'], '', empty($r['spam'])); ?>
            <span class="pf-from" data-no-i18n><?php echo $isNew ? '<span class="pf-dot" aria-hidden="true"></span><span class="pf-sr">Ungelesen: </span>' : ''; ?><?php echo e($sender($r)); ?></span>
            <span class="pf-when"><?php echo $when((int)$r['received']); ?></span>
            <span class="pf-sub" data-no-i18n><?php echo e($r['subject'] !== '' ? $r['subject'] : '(ohne Betreff)'); ?></span>
            <span class="pf-pre" data-no-i18n><?php echo e(mb_substr($pv, 0, 140)); ?></span>
            <span class="pf-mk"><?php
                if ($tn > 1) echo '<span class="pf-th" title="' . $tn . ' Nachrichten mit diesem Betreff">' . $tn . '</span><span class="pf-sr"> Nachrichten in dieser Unterhaltung</span>';
                if ((int)$r['starred']) echo '<span title="Markiert">' . gn_ui('stern') . '</span><span class="pf-sr"> markiert</span>';
                if ((int)$r['attachments']) echo '<span title="Anhang entfernt">' . gn_ui('link') . '</span><span class="pf-sr"> Anhang entfernt</span>';
                if ($r['kind'] === 'bounce') echo '<span title="Unzustellbar-Meldung">↩</span><span class="pf-sr"> Unzustellbar-Meldung</span>';
                if ((int)$r['spam'] === 1 && $folder !== 'spam') echo '<span title="Spam">' . gn_ui('verboten') . '</span><span class="pf-sr"> Spam</span>';
            ?></span></a></li>
    <?php endforeach; ?>
    </ul></div>
<?php endif; ?>
</section>
<?php endif; ?>
<?php if ($compose): ?>
<section class="pf-reader pf-card sz-m" aria-labelledby="pf-new"><h2 id="pf-new" style="margin:0 0 12px"><?php echo $compose['reply'] ? '↩ Antworten' : 'Neue Nachricht'; ?></h2>
    <form method="POST" action="postfach.php" class="pf-form"><?php echo $boxIn; ?><input type="hidden" name="action" value="send"><input type="hidden" name="reply" value="<?php echo (int)$compose['reply']; ?>">
        <?php if ($senderAuswahl): ?><label>Von<select name="from" data-no-i18n><?php foreach (array_merge([$main], $senderAuswahl) as $fa): ?><option value="<?php echo e($fa); ?>"<?php echo $fa === ($compose['from'] ?? '') ? ' selected' : ''; ?>><?php echo e(user_label($me) . ' <' . $fa . '>'); ?></option><?php endforeach; ?></select></label>
        <?php else: ?><p class="pf-muted" style="margin:0">Von: <code data-no-i18n><?php echo e($box !== '' ? team_display_name() . ' <' . $boxAddr . '>' : user_label($me) . ' <' . $main . '>'); ?></code></p><?php endif; ?>
        <label>An (Adressen mit Komma getrennt, höchstens <?php echo $unlimited ? MAIL_MAX_RCPT_ROOT : MAIL_MAX_RCPT; ?>)<input name="to" required maxlength="<?php echo $unlimited ? MAIL_MAX_TO_LEN_ROOT : MAIL_MAX_TO_LEN; ?>" autocomplete="off" inputmode="email" value="<?php echo e((string)$compose['to']); ?>" data-no-i18n></label>
        <label>Betreff<input name="subject" maxlength="200" value="<?php echo e((string)$compose['subject']); ?>" data-no-i18n></label>
        <label>Nachricht (nur Text, keine Anhänge)<textarea name="body" maxlength="<?php echo MAIL_MAX_BODY; ?>" data-no-i18n><?php echo e((string)$compose['body']); ?></textarea></label>
        <div class="pf-acts"><button class="btn btn-gold">Senden</button><a class="btn btn-sm" href="<?php echo e($url()); ?>" data-pf-key="esc">Abbrechen</a>
            <span class="pf-muted"><?php echo $unlimited ? 'Ohne Tageslimit (RootAdmin)' : 'Heute noch ' . $left . ' von ' . MAIL_DAILY_CAP . ' Empfängern'; ?> · jede gesendete Mail wird protokolliert.</span></div>
    </form>
</section>
<?php elseif ($cur): $id = (int)$cur['id']; $trash = $cur['trashed_at'] !== null; ?>
<article class="pf-reader pf-card sz-m" aria-labelledby="pf-subj">
    <div class="pf-tb" role="toolbar" aria-label="Nachricht">
        <?php if ($canSend && $cur['kind'] !== 'bounce'): ?><a class="btn btn-sm btn-gold" href="<?php echo e($url('antwort=' . $id)); ?>" data-pf-key="r">↩ Antworten</a><?php endif; ?>
        <form method="POST" action="postfach.php"><?php echo $boxIn; ?><input type="hidden" name="action" value="unread"><input type="hidden" name="id" value="<?php echo $id; ?>"><button class="btn btn-sm" data-pf-key="u" title="Als ungelesen markieren (u)">Ungelesen</button></form>
        <form method="POST" action="postfach.php"><?php echo $boxIn; ?><input type="hidden" name="action" value="<?php echo (int)$cur['starred'] ? 'unstar' : 'star'; ?>"><input type="hidden" name="id" value="<?php echo $id; ?>"><button class="btn btn-sm" data-pf-key="s" aria-pressed="<?php echo (int)$cur['starred'] ? 'true' : 'false'; ?>" title="Stern (s)"><?php echo (int)$cur['starred'] ? 'Markiert' : '☆ Stern'; ?></button></form>
        <form method="POST" action="postfach.php"><?php echo $boxIn; ?><input type="hidden" name="action" value="<?php echo (int)$cur['spam'] === 1 ? 'nospam' : 'spam'; ?>"><input type="hidden" name="id" value="<?php echo $id; ?>"><button class="btn btn-sm"><?php echo (int)$cur['spam'] === 1 ? 'Kein Spam' : 'Spam'; ?></button></form>
        <?php if ($folders || $box === '' || $trash || (int)$cur['spam'] === 1): ?><form method="POST" action="postfach.php"><?php echo $boxIn; ?><input type="hidden" name="action" value="move"><input type="hidden" name="id" value="<?php echo $id; ?>"><label class="pf-sr" for="pf-mv">Verschieben nach</label><select name="folder" id="pf-mv"><option value="0">Posteingang</option><?php foreach ($folders as $f): ?><option value="<?php echo (int)$f['id']; ?>"<?php echo (int)($cur['folder_id'] ?? 0) === (int)$f['id'] ? ' selected' : ''; ?> data-no-i18n><?php echo e((string)$f['name']); ?></option><?php endforeach; ?></select><button class="btn btn-sm" title="Verschieben">↪<span class="pf-sr"> Verschieben</span></button></form><?php endif; ?>
        <form method="POST" action="postfach.php"><?php echo $boxIn; ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo $id; ?>"><button class="btn btn-sm btn-danger" data-pf-key="e"<?php echo $trash ? ' data-pf-final' : ''; ?> title="Löschen (e / Entf)"><?php echo $trash ? 'Endgültig löschen' : 'Löschen'; ?></button></form>
    </div>
    <div class="pf-subjrow"><h2 id="pf-subj" data-no-i18n><?php echo e($cur['subject'] !== '' ? $cur['subject'] : '(ohne Betreff)'); ?></h2>
        <a class="btn btn-sm" href="<?php echo e($back2); ?>" data-pf-key="esc" title="Schließen (Esc)">✕ Schließen</a></div>
    <?php if ((int)$cur['spam'] === 1): ?><p class="pf-warn" role="note"><?= gn_ui('warnung') ?> Vom Spamfilter markiert – nicht auf Links klicken, wenn du den Absender nicht kennst.</p><?php endif; ?>
    <?php if ($cur['kind'] === 'bounce'): ?><p class="pf-warn" role="note">↩ Unzustellbar-Meldung: eine deiner Mails ist nicht angekommen (Grund steht unten).</p><?php endif; ?>
    <div class="pf-hd"><?php echo $avatar((string)$cur['from_name'], (string)$cur['from_addr'], '', empty($cur['spam'])); ?>
        <b data-no-i18n><?php echo e($sender($cur)); ?></b>
        <time datetime="<?php echo e(date('c', (int)$cur['received'])); ?>"><?php echo e(date('d.m.Y H:i', (int)$cur['received'])); ?></time>
        <span class="pf-muted" data-no-i18n><?php echo e((string)$cur['from_addr']); ?></span>
    </div>
    <details class="pf-more"><summary>Details (An, Größe)</summary>
        <dl class="pf-dl"><dt>Von</dt><dd data-no-i18n><?php echo e($cur['from_name'] !== '' ? $cur['from_name'] . ' <' . $cur['from_addr'] . '>' : $cur['from_addr']); ?></dd>
            <?php if ((string)$cur['rcpt'] !== ''): ?><dt>An</dt><dd data-no-i18n><?php echo e((string)$cur['rcpt']); ?></dd><?php endif; ?>
            <dt>Empfangen</dt><dd><?php echo e(date('d.m.Y H:i', (int)$cur['received'])); ?></dd><dt>Größe</dt><dd><?php echo e($fmtSize((int)$cur['size'])); ?><?php echo (int)$cur['attachments'] ? ' · Anhang entfernt' : ''; ?></dd></dl>
    </details>
    <?php if ((string)$cur['body_html_sanitized'] !== ''): ?><p class="pf-view"><a href="<?php echo e($url('id=' . $id)); ?><?php echo $html ? '' : '&amp;ansicht=html'; ?><?php echo $keep; ?>"><?php echo $html ? 'Als Text anzeigen' : 'HTML-Ansicht (ohne Bilder)'; ?></a></p><?php endif; ?>
    <?php if ($html): ?><div class="pf-body pf-html" data-no-i18n><?php echo (string)$cur['body_html_sanitized']; /* bereits streng bereinigt: inbox_html_sanitize() */ ?></div>
    <?php else: ?><div class="pf-body" data-no-i18n><?php echo e((string)$cur['body_text'] !== '' ? $cur['body_text'] : '(kein Text)'); ?></div><?php endif; ?>
</article>
<?php elseif ($sentCur): ?>
<article class="pf-reader pf-card sz-m" aria-labelledby="pf-subj">
    <div class="pf-tb" role="toolbar" aria-label="Gesendete Nachricht">
        <?php if ($box === '' || $teamWrite): ?><form method="POST" action="postfach.php"><?php echo $boxIn; ?><input type="hidden" name="action" value="sent_delete"><input type="hidden" name="id" value="<?php echo (int)$sentCur['id']; ?>"><button class="btn btn-sm btn-danger" data-pf-key="e" data-pf-final title="Löschen (e / Entf)">Löschen</button></form><?php endif; ?>
    </div>
    <div class="pf-subjrow"><h2 id="pf-subj" data-no-i18n><?php echo e($sentCur['subject'] !== '' ? $sentCur['subject'] : '(ohne Betreff)'); ?></h2>
        <a class="btn btn-sm" href="<?php echo e($url('ordner=gesendet')); ?>" data-pf-key="esc" title="Schließen (Esc)">✕ Schließen</a></div>
    <dl class="pf-dl" style="margin:0 0 12px"><dt>Von</dt><dd data-no-i18n><?php echo e((string)$sentCur['from_addr']); ?></dd><?php if ($box !== ''): ?><dt>Geschrieben von</dt><dd data-no-i18n><?php echo e($sentBy[(int)$sentCur['user_id']] ?? (($sx = user_load((int)$sentCur['user_id'])) ? user_label($sx) : 'gelöschtes Konto')); ?></dd><?php endif; ?><dt>An</dt><dd data-no-i18n><?php echo e((string)$sentCur['to_addrs']); ?></dd>
        <dt>Gesendet</dt><dd><?php echo e(date('d.m.Y H:i', (int)$sentCur['sent_at'])); ?><?php echo $sentCur['status'] !== 'sent' ? ' · vom Mailserver nicht angenommen' : ''; ?></dd></dl>
    <div class="pf-body" data-no-i18n><?php echo e((string)$sentCur['body_text'] !== '' ? (string)$sentCur['body_text'] : '(kein Text)'); ?></div>
</article>
<?php elseif (isset($_GET['id']) || isset($_GET['gesendet'])): ?><section class="pf-card sz-xl pf-toast err" role="alert"><p style="margin:0">Diese Nachricht gibt es nicht (mehr).</p></section><?php endif; ?>
</div>
</main>
<script src="assets/js/postfach.js"></script>
</body></html>
