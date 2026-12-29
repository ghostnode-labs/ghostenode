<?php
declare(strict_types=1);
/**
 * 6.6 „Mein Bereich“ – Darstellung, Benachrichtigungen, Webhooks, Lizenzen, öffentliches Profil, Datenschutz.
 * <title>Mein Bereich</title>
 * Nur für angemeldete Konten; Passwort, Zwei-Faktor und Geräte bleiben unter „Mein Konto“ (admin.php?tab=account).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/me.php';

$me = current_user();
if (!$me) {   // ✉️ „Postfach anlegen“ der Mail-Startseite: nach der Anmeldung wieder hierher (nur diese interne Seite + geprüfte Domain)
    $next = 'me.php';
    if (($_GET['tab'] ?? '') === 'ghostmail') {
        $d = is_string($_GET['domain'] ?? null) && preg_match('/^[a-z0-9.\-]{4,200}$/', $_GET['domain']) ? $_GET['domain'] : '';
        $next .= '?tab=ghostmail' . ($d !== '' ? '&domain=' . $d : '');
    }
    header('Location: admin.php?next=' . ($next === 'me.php' ? $next : rawurlencode($next))); exit;
}
guard_post();
$uid = (int)$me['id'];
$tab = preg_replace('/[^a-z]/', '', (string)($_GET['tab'] ?? $_POST['tab'] ?? 'notes')) ?: 'notes';
$msg = ''; $err = '';
$gpNeu = null;

if (($_GET['export'] ?? '') === '1') {   // Datenschutz: alle eigenen Daten
    audit('Datenexport', 'eigene Daten heruntergeladen', 'info', $me);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="ghostnode-meine-daten_' . date('Y-m-d') . '.json"');
    header('Cache-Control: no-store');
    echo json_encode(me_export($me), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        switch ((string)($_POST['action'] ?? '')) {
            case 'look': me_look_save($uid, $_POST); $msg = 'Darstellung gespeichert.'; break;
            case 'sitetheme':   // Umschalter im Menü (fetch, ohne Seitenwechsel)
                me_site_theme_save($uid, (string)($_POST['theme'] ?? ''));
                header('Content-Type: application/json; charset=utf-8'); echo '{"ok":true}'; exit;
            case 'profile': me_profile_save($uid, $_POST); $msg = 'Profil gespeichert.'; break;
            case 'pb':   // 9.9: Seiten-Baukasten (inc/modules/pageblocks.php) – nur das eigene Profil, geprüfte Blöcke
                require_once __DIR__ . '/inc/modules/pageblocks.php';
                try { $msg = pb_editor_post($uid, $_POST); } catch (PbError | CrError $e) { $err = $e->getMessage(); if (($_POST['do'] ?? '') === 'add') $pbNew = (string)($_POST['t'] ?? ''); }
                break;
            case 'pb_new': $pbNew = (string)($_POST['t'] ?? ''); break;
            case 'layout':   // 9.3: Profil-Karten anordnen (Größe, Reihenfolge, zeigen/verbergen) – ↑/↓ sind normale Formular-Knöpfe (Tastatur)
                me_layout_save($uid, $_POST);
                $msg = !empty($_POST['reset']) ? 'Standard-Anordnung wiederhergestellt.' : (($_POST['move'] ?? '') !== '' ? 'Karte verschoben.' : 'Anordnung gespeichert.');
                if (($_POST['move'] ?? '') !== '') $GLOBALS['me_focus'] = (string)$_POST['move'];
                break;
            case 'newsletter':   // 9.3: Creator-Newsletter (doppeltes Opt-in)
                require_once __DIR__ . '/inc/modules/newsletter.php';
                if (($_POST['do'] ?? '') === 'off') { news_unsubscribe_user($uid); $msg = 'Vom Newsletter abgemeldet – deine Adresse ist gelöscht.'; }
                else $msg = news_subscribe(trim((string)($_POST['email'] ?? '')) ?: (string)(user_load($uid)['email'] ?? ''), $uid);
                break;
            case 'hooks': me_hooks_save($uid, $_POST); $msg = 'Webhooks gespeichert.'; break;
            case 'hooktest': {
                $h = array_values(array_filter((array)(me_get($uid)['d']['hooks'] ?? []), fn($x) => ($x['id'] ?? '') === (string)($_POST['id'] ?? '')))[0] ?? null;
                if (!$h) throw new RuntimeException('Webhook nicht gefunden.');
                $msg = me_hook_send($h['url'], 'Test von GhostNode – dein Webhook funktioniert.', [], (string)($h['secret'] ?? '')) ? 'Test gesendet ✓' : '';
                if ($msg === '') throw new RuntimeException('Test fehlgeschlagen – Adresse prüfen.');
                break;
            }
            case 'seen': me_notes_seen($uid); $msg = 'Alles als gelesen markiert.'; break;
            case 'age18_nsfw': {   // 2026-12-18: eigener NSFW-Schalter bei Verified 18+ am Webseiten-Konto (inc/modules/age18acc.php)
                require_once __DIR__ . '/inc/modules/age18acc.php';
                try { $msg = acc18_set_nsfw($me, ($_POST['on'] ?? '') === '1'); } catch (Acc18Error $e) { $err = $e->getMessage(); }
                break;
            }
            case 'age18': {   // 9.4: hier bestätigt die Person selbst (VRChats eigene Altersverifizierung); einzige Ausnahme: manuelle Freigabe der Besitzerin (inc/admin/nexus_tabs.php)
                require_once __DIR__ . '/inc/modules/nexusacct.php';
                if (nw_rate_over('age|' . $uid, 3)) throw new RuntimeException('Bitte einen Moment warten und dann noch einmal versuchen.');
                $r = nx_web_verify18($uid);
                audit('18+ über VRChat bestätigen', $r['ok'] ? 'bestätigt' : 'nicht bestätigt', $r['ok'] ? 'info' : 'warn', $me);
                if ($r['ok']) $msg = $r['msg']; else $err = $r['msg'];
                break;
            }
            case 'av_upload': case 'av_source': case 'av_reset':   // 9.6: Profilbild (inc/modules/avatar.php) – eigenes Bild, Fursona, Discord, VRChat, Geistling
                require_once __DIR__ . '/inc/modules/avatar.php';
                try {
                    if ($_POST['action'] === 'av_reset') { av_reset($uid, $me); $msg = 'Profilbild zurückgesetzt – du hast jetzt den Geistling.'; }
                    elseif ($_POST['action'] === 'av_source') { av_use_source($uid, (string)($_POST['src'] ?? ''), $me); $msg = 'Profilbild übernommen.'; }
                    else { av_upload($uid, (array)($_FILES['avatar'] ?? []), ['x' => $_POST['cx'] ?? 0, 'y' => $_POST['cy'] ?? 0, 'size' => $_POST['cs'] ?? 0], $me, (string)($_POST['src'] ?? 'upload')); $msg = 'Profilbild gespeichert.'; }
                } catch (AvError $e) { $err = $e->getMessage(); }
                break;
            case 'priv': $msg = me_privacy_act($uid, (string)($_POST['do'] ?? ''), $_POST); break;   // 8.1 Datenschutz-Center
            case 'ap_set':   // 9.2 Fediverse: alle Schalter auf einmal (nicht angehakt = aus)
                require_once __DIR__ . '/inc/modules/activitypub.php';
                ap_set($uid, array_combine(array_keys(AP_USER_KEYS), array_map(fn($k) => !empty($_POST[$k]) ? 1 : 0, array_keys(AP_USER_KEYS))));
                $msg = 'Fediverse-Einstellungen gespeichert.'; break;
            case 'ap_follower':
                require_once __DIR__ . '/inc/modules/activitypub.php';
                $do = (string)($_POST['do'] ?? '');
                if (!in_array($do, ['accept', 'reject', 'remove', 'block_actor', 'block_domain'], true)) throw new RuntimeException('Unbekannte Aktion.');
                $msg = ap_follower_act($uid, (string)($_POST['actor'] ?? ''), $do)['msg']; break;
            case 'ap_unblock':
                require_once __DIR__ . '/inc/modules/activitypub.php';
                ap_block_remove((string)($_POST['kind'] ?? '') === 'actor' ? 'actor' : 'domain', (string)($_POST['value'] ?? ''), $uid); $msg = 'Sperre aufgehoben.'; break;
            case 'ap_share':
                require_once __DIR__ . '/inc/modules/activitypub.php';
                $r = ap_post_share($uid, (int)($_POST['post'] ?? 0), !empty($_POST['share']));
                $msg = $r['share'] ? ($r['federated'] ? 'Beitrag wird im Fediverse geteilt.' : 'Zum Teilen markiert – erscheint, sobald dein Fediverse-Profil an ist.') : 'Beitrag wird nicht mehr geteilt (Löschung an die Follower).'; break;
            case 'docs_key_save': case 'docs_key_clear':   // CryptPad-Schlüssel für „Mehr Speicher“ (inc/modules/docs.php)
                require_once __DIR__ . '/inc/modules/docs.php';
                if ($_POST['action'] === 'docs_key_clear') { docs_key_clear($me); $msg = 'CryptPad-Schlüssel gelöscht.'; }
                else { docs_key_set($me, (string)($_POST['docs_key'] ?? '')); $msg = 'CryptPad-Schlüssel gespeichert.'; }
                break;
            case 'kofi_code': case 'kofi_unlink':   // 💖 Ko-fi-Mitgliedschaft → Rolle „Supporter“ (inc/modules/kofirole.php)
                require_once __DIR__ . '/inc/modules/kofirole.php'; require_once __DIR__ . '/inc/modules/nexuswarn.php';
                if (!empty($me['preview'])) throw new RuntimeException('Nicht während „Ansicht als Rolle“.');
                if (nw_rate_over('kofi-code|' . $uid, 5)) throw new RuntimeException('Bitte einen Moment warten und dann noch einmal versuchen.');
                if ($_POST['action'] === 'kofi_unlink') { kr_unlink($uid); $msg = 'Ko-fi-Verknüpfung gelöst – künftige Zahlungen werden nicht mehr automatisch zugeordnet.'; }
                else { $GLOBALS['kofi_new_code'] = kr_code_new($uid); $msg = 'Neuer Ko-fi-Code erzeugt.'; }
                break;
            case 'gsa_request': case 'gsa_cancel':   // 🎮💾 Antrag auf Gameserver bzw. mehr Speicher (inc/modules/gsantrag.php) – entscheiden nur Besitzerin/Recht gameserver.approve
                require_once __DIR__ . '/inc/modules/gsantrag.php'; require_once __DIR__ . '/inc/modules/nexuswarn.php';
                if (!empty($me['preview'])) throw new RuntimeException('Nicht während „Ansicht als Rolle“.');
                if (nw_rate_over('gsa|' . $uid, 10)) throw new RuntimeException('Bitte einen Moment warten und dann noch einmal versuchen.');
                try {
                    if ($_POST['action'] === 'gsa_cancel') $msg = gsa_cancel($me, (int)($_POST['id'] ?? 0));
                    else {
                        $gk = (string)($_POST['kind'] ?? '');
                        $gr = gsa_request($me, $gk, ['game' => $_POST['game'] ?? '', 'reason' => $_POST['reason'] ?? '', 'rules' => $_POST['rules'] ?? '']);
                        $msg = $gr['status'] === 'warteliste' ? 'Antrag gestellt – alle Plätze sind vergeben, er steht auf der Warteliste.' : 'Antrag gestellt – du bekommst die Entscheidung als Nachricht in dein Postfach.';
                    }
                } catch (InvalidArgumentException $e) { throw new RuntimeException($e->getMessage()); }
                break;
            case 'mrg_request': case 'mrg_cancel': case 'mrg_password':   // ✉️ GhostMail-Postfach beantragen / Antrag zurückziehen / Passwort festlegen (inc/modules/mailreg.php) – entscheiden nur Besitzerin/Recht mail.admin
                require_once __DIR__ . '/inc/modules/mailreg.php'; require_once __DIR__ . '/inc/modules/nexuswarn.php';
                if (!empty($me['preview'])) throw new RuntimeException('Nicht während „Ansicht als Rolle“.');
                if (nw_rate_over('mrg|' . $uid, $_POST['action'] === 'mrg_password' ? 6 : 10)) throw new RuntimeException('Bitte einen Moment warten und dann noch einmal versuchen.');
                if (nw_rate_over('mrg-ip|' . client_ip(), 30)) throw new RuntimeException('Bitte einen Moment warten und dann noch einmal versuchen.');
                try {
                    if ($_POST['action'] === 'mrg_cancel') $msg = mrg_cancel($me, (int)($_POST['id'] ?? 0));
                    elseif ($_POST['action'] === 'mrg_password') $msg = mrg_set_password($me, (int)($_POST['id'] ?? 0), (string)($_POST['pw'] ?? ''), (string)($_POST['pw2'] ?? ''));
                    else {
                        $mr = mrg_request($me, ['name' => $_POST['name'] ?? '', 'domain' => $_POST['domain'] ?? '', 'rules' => $_POST['rules'] ?? '']);
                        $msg = $mr['status'] === 'aktiv' ? 'Postfach ' . $mr['address'] . ' angelegt – lege jetzt dein Passwort fest.' : ($mr['status'] === 'fehler' ? 'Antrag gespeichert – das Postfach wird in Kürze eingerichtet.' : 'Antrag gestellt – du bekommst die Entscheidung als Nachricht in dein Postfach.');
                    }
                } catch (InvalidArgumentException $e) { throw new RuntimeException($e->getMessage()); }
                unset($_POST['pw'], $_POST['pw2']);
                break;
            case 'lic_xfer': case 'lic_xfer_ans': case 'lic_dev': case 'lic_remind':   // 9.9 Lizenzen 2.0 (inc/modules/nexuslic.php)
                require_once __DIR__ . '/inc/modules/nexuslic.php';
                if (!empty($me['preview'])) throw new RuntimeException('Nicht während „Ansicht als Rolle“.');
                try {
                    $act = (string)$_POST['action'];
                    if ($act === 'lic_remind') { $dd = nl_remind_set($uid, (int)($_POST['days'] ?? -1)); $msg = $dd ? 'Erinnerung ' . $dd . ' Tage vor Ablauf.' : 'Erinnerung ausgeschaltet.'; }
                    elseif ($act === 'lic_dev') {
                        $on = ($_POST['on'] ?? '0') === '1';
                        nl_device_set(nl_key_of_vid(nl_user_vid($uid), (string)($_POST['kid'] ?? '')), (int)($_POST['dev'] ?? 0), !$on, 'web:' . user_label($me));
                        audit($on ? 'Nexus-Lizenz: Gerät wieder zugelassen' : 'Nexus-Lizenz: Gerät entfernt', (string)($_POST['kid'] ?? ''), 'security', $me);
                        $msg = $on ? 'Gerät wieder zugelassen.' : 'Gerät entfernt – die App auf diesem Gerät legt den Schlüssel bei der nächsten Prüfung weg.';
                    } elseif ($act === 'lic_xfer') {
                        $xr = nl_transfer_start($uid, (string)($_POST['kid'] ?? ''), (string)($_POST['to'] ?? ''), 'web:' . user_label($me));
                        $msg = 'Anfrage an „' . $xr['to'] . '“ geschickt – der Schlüssel wechselt erst, wenn das Konto annimmt (' . NL_XFER_DAYS . ' Tage Zeit).';
                    } else {
                        $op = (string)($_POST['op'] ?? '');
                        $xr = nl_transfer_answer($uid, (string)($_POST['tid'] ?? ''), $op, 'web:' . user_label($me));
                        $msg = ['accepted' => 'Schlüssel übernommen – er erscheint in der App über dein Nexus-Konto automatisch.', 'declined' => 'Übertragung abgelehnt.', 'cancelled' => 'Übertragung zurückgezogen.'][$xr['status']] ?? 'Erledigt.';
                    }
                } catch (NwError $e) { throw new RuntimeException($e->getMessage()); }
                break;
            case 'ghostpush':   // GhostPush: eigene Geräte (Recht „push.use“), Server-Warnungen nur Besitzerin/RootAdmin mit Zwei-Faktor (inc/modules/ghostpush_view.php)
                require_once __DIR__ . '/inc/modules/ghostpush_view.php';
                $gr = gpush_me_action($me, $_POST); $msg = $gr['msg']; $gpNeu = $gr['neu'];
                if ($gpNeu) header('Cache-Control: no-store');
                break;
            case 'delete':
                me_delete(user_load($uid) + $me, (string)($_POST['confirm'] ?? ''), (string)($_POST['password'] ?? ''));
                auth_logout();
                header('Location: index.php?bye=1');
                exit;
        }
    } catch (Throwable $e) { $err = $e->getMessage(); }
}
$p = me_get($uid); $d = $p['d'];
$TABS = ['notes' => ['🔔', 'Benachrichtigungen'], 'avatar' => ['🖼', 'Profilbild'], 'age' => ['🔞', 'Altersfreigabe'], 'look' => ['🎨', 'Darstellung'], 'profile' => ['🌐', 'Öffentliches Profil'], 'blocks' => ['🧱', 'Seiten-Baukasten'], 'fedi' => ['🐘', 'Fediverse'], 'hooks' => ['🪝', 'Webhooks'], 'lic' => ['🔑', 'Lizenzen'], 'gameserver' => ['🎮', 'Gameserver'], 'ghostmail' => ['✉️', 'GhostMail'], 'speicher' => ['💾', 'Mehr Speicher'], 'kofi' => ['💖', 'Ko-fi'], 'privacy' => ['🛡', 'Datenschutz']];
require_once __DIR__ . '/inc/modules/docs.php';
if (docs_user_allowed($me) && docs_url() !== '') $TABS = array_slice($TABS, 0, -1, true) + ['docs' => ['📝', 'Dokumente']] + array_slice($TABS, -1, 1, true);   // vor „Datenschutz“
require_once __DIR__ . '/inc/modules/ghostpush.php';
if (gpush_view_ok($me)) $TABS = array_slice($TABS, 0, -1, true) + ['push' => ['🔔', 'GhostPush']] + array_slice($TABS, -1, 1, true);   // Recht „push.use“ (Besitzerin/RootAdmin immer)
require_once __DIR__ . '/inc/modules/mailreg.php';
if (!mrg_tab_visible($me)) unset($TABS['ghostmail']);   // ✉️ nur mit eingerichtetem Mailcow + Domain (oder schon vorhandenem Postfach)
if (!isset($TABS[$tab])) $tab = 'notes';
$notes = $tab === 'notes' ? me_notes($me) : [];
$unread = $tab === 'notes' ? count(array_filter($notes, fn($n) => $n['new'])) : 0;
$lic = null;
if ($tab === 'lic') { require_once __DIR__ . '/inc/modules/nexuslic.php'; try { $lic = nl_user_overview($uid); } catch (Throwable $e) { $lic = ['linked' => false, 'keys' => [], 'incoming' => [], 'remind' => NL_REMIND_DEFAULT]; $err = $err ?: 'Lizenzen gerade nicht verfügbar.'; } }   // 9.9 Lizenzen 2.0
$base = acc_base_url();
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Mein Bereich · GhostNode</title>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.me{padding:0;display:block}
.me-wrap{box-sizing:border-box;width:100%;max-width:980px;margin:0 auto;padding:20px 20px 60px}
.me-wrap.me-push{max-width:1240px}
.me-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:14px 0 18px}
.me-tabs a{padding:8px 12px;border:1px solid var(--border-color);color:var(--text-muted);text-decoration:none;font-size:.85rem}
.me-tabs a.on{color:var(--accent-cyan);border-color:var(--accent-cyan);background:rgba(56,213,230,.08)}
.me-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:16px 18px;margin-bottom:14px;clip-path:var(--cut-md)}
.me-card h3{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:1px}
.me-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:8px 0}
.me-row label{min-width:160px;color:var(--text-muted);font-size:.85rem}
.me-row select,.me-row input[type=text],.me-row input[type=url],.me-row input[type=password]{flex:1;min-width:200px;width:auto}
.me-note{display:flex;gap:12px;align-items:flex-start;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.06);text-decoration:none;color:inherit}
.me-note b{display:block}.me-note small{color:var(--text-muted)}.me-note.new b::after{content:' • neu';color:var(--accent-cyan);font-size:.75rem}
.me-note span:first-child{font-size:1.3rem}
.me-themes{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:8px;width:100%}
.me-themes label{display:flex;gap:6px;align-items:center;padding:8px;border:1px solid var(--border-color);cursor:pointer;min-width:0}
.ok{color:var(--accent-green)}.bad{color:var(--accent-red)}
.gsa-why{white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0;padding:8px 10px;border-left:3px solid var(--border-color)}.me-row textarea{font:inherit;color:inherit;background:var(--panel-bg);border:1px solid var(--border-color);padding:8px;min-height:88px}
.me-card ul{margin:6px 0 10px;padding-left:20px}
.lic-key{border-bottom:1px solid rgba(255,255,255,.08);padding:6px 0 10px}.lic-key:last-child{border-bottom:0}
.lic-dev summary{cursor:pointer;min-height:28px;display:flex;align-items:center;color:var(--accent-cyan);font-size:.85rem}.lic-dev summary:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
.muted{color:var(--text-muted);font-size:.85rem}
.me-age-acts{display:flex;flex-wrap:wrap;gap:10px;margin:10px 0}.me-card .me-age-btn{min-height:44px;display:inline-flex;align-items:center;justify-content:center;flex:1 1 240px;box-sizing:border-box;text-decoration:none}.me-card .me-age-btn[aria-disabled="true"]{cursor:not-allowed;border-style:dashed}.me-age-st{margin:8px 0}
code{background:rgba(255,255,255,.06);padding:1px 6px}
</style></head><body class="me">
<div class="me-wrap<?php echo $tab === 'push' ? ' me-push' : ''; ?>"<?php echo $tab === 'push' ? ' data-nxm-c4="940"' : ''; ?>>
<h1 style="margin:0"><?php echo gn_icon_html($TABS[$tab][0], 'me:' . $tab, 32); ?> Mein Bereich</h1>
<p class="muted"><b data-no-i18n>GhostID <?php echo $uid; ?></b> <button type="button" class="btn btn-sm" data-copy-ghostid="<?php echo $uid; ?>" aria-label="GhostID kopieren">Kopieren</button></p>
<p class="muted">Die feste Nummer deines Kontos – sie ändert sich nie und steht nur dir in „Mein Bereich“.</p>
<p class="muted">Angemeldet als <b><?php echo e(user_label($me)); ?></b> · Passwort, Zwei-Faktor und Geräte findest du unter <a href="admin.php?tab=account">Mein Konto</a>.</p>
<nav class="me-tabs"><?php foreach ($TABS as $k => [$i, $l]) echo '<a href="me.php?tab=' . $k . '"' . ($k === $tab ? ' class="on"' : '') . '>' . gn_icon_html($i, 'me:' . $k, 20) . ' ' . e($l) . '</a>'; ?></nav>
<?php if ($msg): ?><div class="me-card ok">✓ <?php echo e($msg); ?></div><?php endif; ?>
<?php if ($err): ?><div class="me-card bad"><?= gn_ui('warnung') ?> <?php echo e($err); ?></div><?php endif; ?>

<?php if ($tab === 'notes' || $tab === 'age'): require_once __DIR__ . '/inc/modules/nexusacct.php'; $ag = nx_web_age_state($uid); ?>
<?php echo me_age_card($uid, $ag, $tab); ?>
<?php require_once __DIR__ . '/inc/modules/auszeit18.php'; echo az18_me_hint($me); require_once __DIR__ . '/inc/modules/adult94.php'; echo a94_me_hint($me); ?>
<?php endif; ?>
<?php if ($tab === 'notes'): ?>
<div class="me-card"><h3><?= gn_img('glocke-pers', 22) ?> Benachrichtigungen <?php if ($unread): ?><small class="muted">(<?php echo $unread; ?> neu)</small><?php endif; ?></h3>
<?php if (!$notes): ?><p class="muted">Gerade nichts Neues.</p><?php endif; ?>
<?php foreach ($notes as $n): ?><a class="me-note<?php echo $n['new'] ? ' new' : ''; ?>" href="<?php echo e($n['href']); ?>"><span><?php echo gn_sym((string)$n['icon']); ?></span><span><b><?php echo e($n['title']); ?></b><small><?php echo e(($n['sub'] ?? '') !== '' ? $n['sub'] : ($n['t'] ? date('d.m.Y H:i', $n['t']) : '')); ?></small></span></a><?php endforeach; ?>
<form method="POST" class="me-row"><input type="hidden" name="tab" value="notes"><button class="btn" name="action" value="seen">✓ Alles gelesen</button></form>
<p class="muted">Neue Versionen, Termine der nächsten 7 Tage und Antworten auf deine Beiträge in der Nexus-Community (wenn dein VRChat-Konto verbunden ist).</p></div>
<?php require_once __DIR__ . '/inc/modules/newsletter.php'; $nls = news_sub_of_user($uid); $acctMail = (string)(user_load($uid)['email'] ?? ''); ?>
<form method="POST" class="me-card" id="newsletter"><input type="hidden" name="tab" value="notes"><input type="hidden" name="action" value="newsletter"><h3><?= gn_img('newsletter', 22) ?> Creator-Newsletter</h3>
<?php if ($nls && $nls['status'] === 'active'): ?><p>✓ Angemeldet mit <code data-no-i18n><?php echo e($nls['email']); ?></code> – seit <?php echo e(date('d.m.Y', (int)$nls['confirmed'])); ?>.</p>
<button class="btn" name="do" value="off">Abbestellen</button>
<?php else: ?><p class="muted">Neuigkeiten für Creator (neue Werkzeuge, Unity-Helfer, Marktplatz, Events) – selten, ohne Werbung, ohne Tracking. Du bekommst zuerst eine Mail mit Bestätigungslink; jede Ausgabe hat einen Abmelde-Link.</p>
<?php if ($nls && $nls['status'] === 'pending'): ?><p>Wartet auf deine Bestätigung (Mail an <code data-no-i18n><?php echo e($nls['email']); ?></code>).</p><?php endif; ?>
<div class="me-row"><label for="nl-mail">E-Mail-Adresse</label><input type="email" id="nl-mail" name="email" maxlength="190" autocomplete="email" value="<?php echo e($nls['email'] ?? $acctMail); ?>" required style="flex:1;min-width:200px"></div>
<button class="btn btn-gold" name="do" value="on">Abonnieren</button><?php if ($nls): ?> <button class="btn" name="do" value="off" formnovalidate>Anmeldung zurückziehen</button><?php endif; ?>
<?php endif; ?></form>

<?php elseif ($tab === 'avatar'): require_once __DIR__ . '/inc/modules/avatar_view.php'; av_me_view($me); ?>

<?php elseif ($tab === 'look'): ?>
<form method="POST" class="me-card"><input type="hidden" name="tab" value="look"><input type="hidden" name="action" value="look"><h3><?= gn_img('creator', 22) ?> Darstellung – gilt auf allen Seiten, wenn du angemeldet bist</h3>
<div class="me-row"><label>Thema</label><div class="me-themes"><?php foreach (ME_THEMES as $k => [$l]) echo '<label><input type="radio" name="theme" value="' . e($k) . '"' . (($d['theme'] ?? 'cyber') === $k ? ' checked' : '') . '> ' . e($l) . '</label>'; ?></div></div>
<div class="me-row"><label>Seiten-Thema</label><div class="me-themes"><?php foreach (['' => 'Browser entscheidet (Menü-Umschalter)', 'ghostnode' => 'GhostNode (dunkel)', 'warm' => 'Warm (hell)'] as $k => $l) echo '<label><input type="radio" name="site_theme" value="' . e($k) . '"' . (($d['site_theme'] ?? '') === $k ? ' checked' : '') . '> ' . e($l) . '</label>'; ?></div></div>
<div class="me-row"><label>Schriftart</label><select name="font"><?php foreach (ME_FONTS as $k => $l) echo '<option value="' . e($k) . '"' . (($d['font'] ?? '') === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></div>
<div class="me-row"><label>Schriftgröße</label><input type="range" name="size" min="85" max="130" step="5" value="<?php echo (int)($d['size'] ?? 100); ?>" oninput="this.nextElementSibling.textContent=this.value+' %'"><b><?php echo (int)($d['size'] ?? 100); ?> %</b></div>
<div class="me-row"><label>Startseite nach dem Anmelden</label><select name="start"><?php foreach (ME_STARTS as $k => $l) echo '<option value="' . e($k) . '"' . (($d['start'] ?? '') === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></div>
<button class="btn">Speichern</button></form>

<?php elseif ($tab === 'profile'): $pubF = me_pub_fields($d); $hasVrc = (bool)me_vrc($uid); ?>
<?php echo me_profile_form($uid, ['tab' => 'profile', 'action' => 'profile']); ?>
<?php $lay = me_layout($d); $layCustom = me_layout_custom($d); $layW = ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4]; $focus = (string)($GLOBALS['me_focus'] ?? ''); ?>
<form method="POST" class="me-card" id="layout"><input type="hidden" name="tab" value="profile"><input type="hidden" name="action" value="layout"><button class="lay-default" tabindex="-1" aria-hidden="true">Speichern</button><h3><?= gn_img('marktplatz', 22) ?> Anordnung deiner Profilseite</h3>
<p class="muted">Reihenfolge, Größe im 4er-Raster (S = 1 Spalte … XL = volle Breite) und welche Karten erscheinen. Karten ohne Inhalt oder ohne Freigabe oben bleiben immer verborgen; eine Lücke am Ende der letzten Reihe wird automatisch gefüllt. <?php echo $layCustom ? '' : '<b>Gerade gilt die Standard-Anordnung.</b>'; ?></p>
<ol class="lay-list">
<?php foreach ($lay as $i => $w): $id = $w['id']; ?><li class="lay-row"><input type="hidden" name="order[]" value="<?php echo e($id); ?>">
<span class="lay-name"><?php echo e(ME_WIDGETS[$id]); ?></span>
<label class="lay-on"><input type="checkbox" name="on[<?php echo e($id); ?>]" value="1"<?php echo $w['on'] ? ' checked' : ''; ?><?php echo $id === 'head' ? ' disabled title="Der Kopf ist immer sichtbar"' : ''; ?>> zeigen</label>
<select name="sz[<?php echo e($id); ?>]" aria-label="Größe: <?php echo e(ME_WIDGETS[$id]); ?>"><?php foreach (ME_WIDGET_SIZES as $k => $l) echo '<option value="' . $k . '"' . ($w['sz'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select>
<span class="lay-mv"><button class="btn btn-sm" name="move" value="<?php echo e($id); ?>:up" aria-label="<?php echo e(ME_WIDGETS[$id]); ?> nach oben"<?php echo $i === 0 ? ' disabled' : ''; ?><?php echo $focus === $id . ':up' ? ' autofocus' : ''; ?>>↑</button><button class="btn btn-sm" name="move" value="<?php echo e($id); ?>:down" aria-label="<?php echo e(ME_WIDGETS[$id]); ?> nach unten"<?php echo $i === count($lay) - 1 ? ' disabled' : ''; ?><?php echo $focus === $id . ':down' ? ' autofocus' : ''; ?>>↓</button></span></li>
<?php endforeach; ?></ol>
<div class="lay-prev" aria-hidden="true"><?php foreach ($lay as $w) if ($w['on']) echo '<span style="grid-column:span ' . $layW[$w['sz']] . '">' . e(ME_WIDGETS[$w['id']]) . '</span>'; ?></div>
<div class="me-row"><button class="btn btn-gold">Anordnung speichern</button><button class="btn" name="reset" value="1">↺ Standard wiederherstellen</button></div></form>
<style>.lay-default{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);border:0;padding:0;margin:-1px}#layout{position:relative}.lay-list{list-style:none;margin:0 0 12px;padding:0}.lay-row{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;padding:8px 0;border-bottom:1px solid var(--border-color)}
.lay-name{flex:1 1 180px;font-weight:600}.lay-on{display:flex;gap:6px;align-items:center;min-height:28px}.lay-row select{min-height:32px}.lay-mv{display:flex;gap:6px}.lay-mv .btn{min-width:36px;min-height:32px}
.lay-prev{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin:6px 0 12px}.lay-prev span{border:1px dashed var(--border-color);padding:8px;font-size:.75rem;color:var(--text-muted);min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
@media (max-width:519px){.lay-prev span{grid-column:1 / -1 !important}}@media (pointer:coarse){.lay-mv .btn,.lay-row select,.lay-on{min-height:44px;min-width:44px}}</style>

<?php elseif ($tab === 'blocks'): require_once __DIR__ . '/inc/modules/pageblocks.php';
echo isset($pbNew) && $pbNew !== '' ? pb_new_html($uid, $pbNew) : pb_editor_html($uid, (string)$p['slug'], (bool)$p['public']); ?>

<?php elseif ($tab === 'fedi'): require_once __DIR__ . '/inc/modules/activitypub.php'; $as = ap_status($uid); $pend = ap_followers_list($uid, 'pending', 1, 100); $fol = ap_followers_list($uid, 'accepted', 1, 200); $blk = ap_blocks_of($uid);
$fa = fn($actor, $do, $label, $cls = '') => '<form method="POST" style="display:inline"><input type="hidden" name="tab" value="fedi"><input type="hidden" name="action" value="ap_follower"><input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="actor" value="' . e($actor) . '"><button class="btn btn-sm ' . $cls . '">' . $label . '</button></form>';
$myPosts = []; $vid = ap_vrc_of($uid);
if ($vid !== '') { try { $st = vrc_db()->prepare("SELECT id, text, created, ap FROM comm_posts WHERE author = ? AND rating = 'sfw' AND parent = 0 AND status = 'visible' ORDER BY id DESC LIMIT 20"); $st->execute([$vid]); $myPosts = $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $myPosts = []; } } ?>
<form method="POST" class="me-card"><input type="hidden" name="tab" value="fedi"><input type="hidden" name="action" value="ap_set"><h3><?= gn_img('fediverse', 22) ?> Profil im Fediverse zeigen (ActivityPub)</h3>
<?php if (!$as['enabled_site']): ?><p class="muted">ActivityPub ist auf dieser Webseite noch nicht freigegeben. Deine Einstellungen werden gespeichert und gelten, sobald die Besitzerin es einschaltet.</p><?php endif; ?>
<?php if (!$as['profile_public']): ?><p class="bad">Erst die <a href="me.php?tab=profile">öffentliche Profilseite</a> einschalten – das Fediverse zeigt nur, was dort freigegeben ist.</p><?php endif; ?>
<p class="muted">Leute auf Mastodon, Misskey, Pixelfed &amp; Co. können dir folgen und sehen deinen Namen, freigegebene Profilfelder und Beiträge, die du teilst. <b>Öffentlich und dauerhaft: Fremde Server können Kopien behalten, auch nach dem Ausschalten.</b> Nie geteilt werden 18+-Inhalte, deine E-Mail und VRChat-IDs (außer dem Link unten, wenn du ihn erlaubst).</p>
<?php foreach (['on' => 'Profil im Fediverse zeigen', 'approve' => 'Folgeanfragen bestätigen (empfohlen)', 'posts_auto' => 'Neue öffentliche Community-Beiträge automatisch teilen', 'followers_public' => 'Follower öffentlich zeigen', 'discoverable' => 'In Verzeichnissen und Suchen der anderen Server auffindbar', 'vrchat_link' => 'VRChat-Profil verlinken (nur wenn auf der Profilseite freigegeben; enthält deine VRChat-ID)'] as $k => $l): ?>
<div class="me-row"><label style="min-width:0"><input type="checkbox" name="<?php echo $k; ?>" value="1"<?php echo !empty($as[$k]) ? ' checked' : ''; ?>> <?php echo e($l); ?></label></div><?php endforeach; ?>
<?php if ($as['handle'] !== '' && $as['profile_public']): ?><div class="me-row"><label>Deine Adresse</label><code data-no-i18n style="user-select:all"><?php echo e($as['handle']); ?></code> <span class="muted"><?php echo $as['live'] ? 'erreichbar' : 'nicht erreichbar'; ?> · <?php echo (int)$as['followers']; ?> Follower · <?php echo (int)$as['pending']; ?> Anfragen</span></div><?php endif; ?>
<button class="btn btn-gold">Speichern</button></form>
<div class="me-card"><h3><?= gn_img('antrag', 22) ?> Folgeanfragen (<?php echo (int)$pend['total']; ?>)</h3><?php if (!$pend['items']): ?><p class="muted">Keine offenen Anfragen.</p><?php endif; ?>
<?php foreach ($pend['items'] as $f): ?><div class="me-row"><span style="flex:1;min-width:200px"><b><?php echo e($f['name']); ?></b> <small class="muted" data-no-i18n><?php echo e($f['handle']); ?></small></span><?php echo $fa($f['actor'], 'accept', '✓ Annehmen', 'btn-gold') . ' ' . $fa($f['actor'], 'reject', 'Ablehnen') . ' ' . $fa($f['actor'], 'block_actor', 'Sperren') . ' ' . $fa($f['actor'], 'block_domain', 'Ganze Instanz'); ?></div><?php endforeach; ?></div>
<div class="me-card"><h3><?= gn_img('freunde', 22) ?> Follower (<?php echo (int)$fol['total']; ?>)</h3><?php if (!$fol['items']): ?><p class="muted">Noch niemand.</p><?php endif; ?>
<?php foreach ($fol['items'] as $f): ?><div class="me-row"><span style="flex:1;min-width:200px"><b><?php echo e($f['name']); ?></b> <small class="muted" data-no-i18n><?php echo e($f['handle']); ?></small> <small class="muted">seit <?php echo e(date('d.m.Y', (int)$f['since'])); ?></small></span><?php echo $fa($f['actor'], 'remove', 'Entfernen') . ' ' . $fa($f['actor'], 'block_actor', 'Sperren') . ' ' . $fa($f['actor'], 'block_domain', 'Ganze Instanz'); ?></div><?php endforeach; ?>
<?php if ($blk): ?><h3 style="margin-top:14px"><?= gn_img('stopp', 22) ?> Meine Sperren</h3><?php foreach ($blk as $b): ?><div class="me-row"><span style="flex:1" data-no-i18n><?php echo e($b['value']); ?></span><form method="POST"><input type="hidden" name="tab" value="fedi"><input type="hidden" name="action" value="ap_unblock"><input type="hidden" name="kind" value="<?php echo e($b['kind']); ?>"><input type="hidden" name="value" value="<?php echo e($b['value']); ?>"><button class="btn btn-sm">Aufheben</button></form></div><?php endforeach; endif; ?></div>
<div class="me-card"><h3><?= gn_img('ghostpad', 22) ?> Meine Community-Beiträge teilen</h3><?php if ($vid === ''): ?><p class="muted">Verbinde dein VRChat-Konto im <a href="nexus.php">VRC Nexus</a>, damit deine Community-Beiträge hier erscheinen.</p><?php elseif (!$myPosts): ?><p class="muted">Keine öffentlichen Beiträge.</p><?php endif; ?>
<?php foreach ($myPosts as $mp): ?><form method="POST" class="me-row"><input type="hidden" name="tab" value="fedi"><input type="hidden" name="action" value="ap_share"><input type="hidden" name="post" value="<?php echo (int)$mp['id']; ?>"><input type="hidden" name="share" value="<?php echo (int)$mp['ap'] ? 0 : 1; ?>">
<span style="flex:1;min-width:200px"><?php echo e(mb_substr((string)$mp['text'], 0, 120)); ?> <small class="muted"><?php echo e(date('d.m.Y', (int)$mp['created'])); ?></small></span><button class="btn btn-sm<?php echo (int)$mp['ap'] ? '' : ' btn-gold'; ?>"><?php echo (int)$mp['ap'] ? 'Nicht mehr teilen' : 'Im Fediverse teilen'; ?></button></form><?php endforeach; ?>
<p class="muted">Nur SFW-Hauptbeiträge mit geprüften SFW-Bildern. 18+-Beiträge und Antworten werden nie geteilt; ausgeblendete oder gelöschte Beiträge werden sofort zurückgezogen.</p></div>

<?php elseif ($tab === 'hooks'): $hooks = (array)($d['hooks'] ?? []); ?>
<div class="me-card"><h3><?= gn_img('haken', 22) ?> Webhooks</h3><p class="muted">Deine Adressen (z. B. ein Discord-Webhook) bekommen eine Nachricht bei neuen VRC-Nexus-Versionen und kurz vor Terminen. Nur https, keine internen Adressen; nach 10 Fehlern wird ein Webhook pausiert. Jede Nachricht ist signiert: <code>X-GhostNode-Signature: sha256=HMAC(Schlüssel, Zeitstempel + "." + Inhalt)</code> und <code>X-GhostNode-Timestamp</code> – so kann dein Server prüfen, dass sie wirklich von GhostNode kommt (Discord ignoriert das einfach).</p>
<?php foreach ($hooks as $h): ?><div class="me-row"><code style="flex:1;overflow:hidden;text-overflow:ellipsis"><?php echo e(preg_replace('#(/[^/]{6})[^/]*$#', '$1…', $h['url'])); ?></code>
<span class="muted"><?php echo e(implode(', ', array_map(fn($x) => ME_HOOK_EVENTS[$x] ?? $x, $h['events']))); ?><?php echo (int)($h['fails'] ?? 0) >= 10 ? ' · pausiert' : ''; ?></span>
<details class="me-sec"><summary title="Signatur-Schlüssel"><?= gn_ui('schloss') ?></summary><?php if (!empty($h['secret'])): ?><code style="user-select:all"><?php echo e($h['secret']); ?></code><?php else: ?><span class="muted">noch keiner</span><?php endif; ?>
<form method="POST" style="display:inline"><input type="hidden" name="tab" value="hooks"><input type="hidden" name="action" value="hooks"><input type="hidden" name="do" value="secret"><input type="hidden" name="id" value="<?php echo e($h['id']); ?>"><button class="btn btn-sm">↻ neu</button></form></details>
<form method="POST"><input type="hidden" name="tab" value="hooks"><input type="hidden" name="id" value="<?php echo e($h['id']); ?>"><button class="btn" name="action" value="hooktest">Test</button></form>
<form method="POST"><input type="hidden" name="tab" value="hooks"><input type="hidden" name="action" value="hooks"><input type="hidden" name="do" value="del"><input type="hidden" name="id" value="<?php echo e($h['id']); ?>"><button class="btn">✕</button></form></div><?php endforeach; ?>
<form method="POST"><input type="hidden" name="tab" value="hooks"><input type="hidden" name="action" value="hooks"><input type="hidden" name="do" value="add">
<div class="me-row"><label>Neue Adresse</label><input type="url" name="url" placeholder="https://discord.com/api/webhooks/…" required></div>
<div class="me-row"><label>Ereignisse</label><?php foreach (ME_HOOK_EVENTS as $k => $l) echo '<label style="min-width:0"><input type="checkbox" name="events[]" value="' . e($k) . '" checked> ' . e($l) . '</label>'; ?></div>
<button class="btn">＋ Hinzufügen</button></form></div>

<?php elseif ($tab === 'lic'): $licStat = ['valid' => ['✓ gültig', 'ok'], 'expiring' => ['läuft bald ab', ''], 'expired' => ['abgelaufen', 'bad'], 'revoked' => ['gesperrt', 'bad']]; ?>
<?php if ($lic['incoming']): ?><div class="me-card" id="lic-in"><h3><?= gn_img('antrag', 22) ?> Übertragung an dich</h3>
<?php foreach ($lic['incoming'] as $t): ?><div class="me-row"><span style="flex:1"><b data-no-i18n><?php echo e($t['from']); ?></b> möchte dir einen Schlüssel übertragen: <?php echo e(implode(', ', array_map(fn($x) => NL_TAGS[$x][0] . ' ' . NL_TAGS[$x][1], $t['tags'])) ?: '–'); ?> · gültig bis <?php echo $t['exp'] ? date('d.m.Y', $t['exp']) : 'unbegrenzt'; ?><br><small class="muted">Anfrage gilt bis <?php echo date('d.m.Y H:i', $t['expires']); ?>. Der Schlüssel wird für dein verbundenes VRChat-Konto neu ausgestellt.</small></span>
<form method="POST"><input type="hidden" name="tab" value="lic"><input type="hidden" name="action" value="lic_xfer_ans"><input type="hidden" name="tid" value="<?php echo e($t['id']); ?>"><button class="btn btn-gold" name="op" value="accept">✓ Annehmen</button> <button class="btn" name="op" value="decline">Ablehnen</button></form></div><?php endforeach; ?></div><?php endif; ?>
<div class="me-card"><h3><?= gn_img('passwort', 22) ?> Meine Lizenzen</h3>
<?php if (!$lic['linked']): ?><p class="muted">Verbinde zuerst dein VRChat-Konto im <a href="nexus.php">VRC Nexus</a> – Schlüssel gehören immer zu einer VRChat-ID (und die VRChat-ID darf nur an dieser einen GhostID hängen).</p>
<?php elseif (!$lic['keys']): ?><p class="muted">Zu <code data-no-i18n><?php echo e($lic['vrc_id']); ?></code> sind keine Schlüssel bekannt. Eingegebene Schlüssel siehst du auch in der App unter Einstellungen → Erweitert.</p>
<?php else: foreach ($lic['keys'] as $k): [$stTxt, $stCls] = $licStat[$k['status']] ?? [$k['status'], '']; $live = in_array($k['status'], ['valid', 'expiring'], true); ?>
<div class="lic-key">
<div class="me-row"><span style="flex:1"><b><?php echo e(implode(', ', array_map(fn($x) => NL_TAGS[$x][0] . ' ' . NL_TAGS[$x][1], $k['tags'])) ?: '–'); ?></b><br><small class="muted">Schlüssel <code data-no-i18n><?php echo e($k['id']); ?></code> · ausgestellt <?php echo $k['iat'] ? date('d.m.Y', $k['iat']) : '–'; ?><?php echo $k['replaced_by'] !== '' ? ' · ersetzt durch <code data-no-i18n>' . e($k['replaced_by']) . '</code>' : ''; ?></small></span>
<span>gültig bis <b><?php echo $k['exp'] ? date('d.m.Y', $k['exp']) : 'unbegrenzt'; ?></b><?php echo $k['days_left'] !== null && $live ? ' <small class="muted">(' . (int)$k['days_left'] . ' Tage)</small>' : ''; ?></span>
<span class="<?php echo $stCls; ?>"><?php echo e($stTxt); ?></span></div>
<details class="lic-dev"<?php echo $live && $k['devices'] ? ' open' : ''; ?>><summary><?= gn_img('geraete', 22) ?> Geräte (<?php echo count(array_filter($k['devices'], fn($d) => !$d['removed'])); ?>)</summary>
<?php if (!$k['devices']): ?><p class="muted">Noch kein Gerät gemeldet – die App meldet sich bei der nächsten Online-Prüfung.</p><?php endif; ?>
<?php foreach ($k['devices'] as $dv): ?><form method="POST" class="me-row"><input type="hidden" name="tab" value="lic"><input type="hidden" name="action" value="lic_dev"><input type="hidden" name="kid" value="<?php echo e($k['id']); ?>"><input type="hidden" name="dev" value="<?php echo (int)$dv['id']; ?>"><input type="hidden" name="on" value="<?php echo $dv['removed'] ? '1' : '0'; ?>">
<span style="flex:1"><span data-no-i18n><?php echo e($dv['name']); ?></span><?php echo $dv['version'] !== '' ? ' <small class="muted" data-no-i18n>v' . e($dv['version']) . '</small>' : ''; ?><br><small class="muted"><?php echo $dv['removed'] ? ($dv['removed_by'] === 'revoked' ? 'durch die Sperre entzogen' : 'entfernt') . ' am ' . date('d.m.Y', $dv['removed_at']) : 'zuletzt geprüft ' . date('d.m.Y H:i', $dv['last_seen']); ?></small></span>
<?php if (!$dv['removed']): ?><button class="btn btn-sm">✕ Entfernen</button><?php elseif ($live): ?><button class="btn btn-sm">↺ Wieder zulassen</button><?php endif; ?></form><?php endforeach; ?></details>
<?php if ($live): ?><details class="lic-dev"><summary>⇄ Übertragen</summary>
<?php if ($k['transfer_pending']): ?><form method="POST" class="me-row"><input type="hidden" name="tab" value="lic"><input type="hidden" name="action" value="lic_xfer_ans"><input type="hidden" name="op" value="cancel"><input type="hidden" name="tid" value="<?php echo e($k['transfer_pending']['id']); ?>"><span style="flex:1" class="muted">Wartet auf Bestätigung des Empfängers (bis <?php echo date('d.m.Y', $k['transfer_pending']['expires']); ?>).</span><button class="btn btn-sm">Zurückziehen</button></form>
<?php elseif ($k['transfer_block'] !== ''): ?><p class="muted"><?php echo e($k['transfer_block']); ?></p>
<?php else: ?><form method="POST" class="me-row"><input type="hidden" name="tab" value="lic"><input type="hidden" name="action" value="lic_xfer"><input type="hidden" name="kid" value="<?php echo e($k['id']); ?>">
<label for="licTo<?php echo e($k['id']); ?>">GhostNode-Benutzername</label><input type="text" id="licTo<?php echo e($k['id']); ?>" name="to" maxlength="64" required autocomplete="off"><button class="btn btn-gold">Anfrage senden</button></form>
<p class="muted">Das andere Konto muss mit seinem VRChat-Konto verbunden sein und bestätigen. Der Schlüssel wird dann für dessen VRChat-ID neu ausgestellt (gleiche Tags, gleicher Ablauf); dein Schlüssel und seine Geräte werden gesperrt. Höchstens <?php echo NL_XFER_DAY_LIMIT; ?> Anfragen am Tag.</p><?php endif; ?></details><?php endif; ?>
</div>
<?php endforeach; endif; ?></div>
<form method="POST" class="me-card"><input type="hidden" name="tab" value="lic"><input type="hidden" name="action" value="lic_remind"><h3><?= gn_img('countdown', 22) ?> Ablauf-Erinnerung</h3>
<div class="me-row"><label for="licRemind">Erinnern</label><select id="licRemind" name="days"><?php foreach (NL_REMIND_CHOICES as $dd) echo '<option value="' . $dd . '"' . ($dd === $lic['remind'] ? ' selected' : '') . '>' . ($dd ? $dd . ' Tage vor Ablauf' : 'nie') . '</option>'; ?></select><button class="btn">Speichern</button></div>
<p class="muted">Die Erinnerung kommt in dein internes Postfach und unter Benachrichtigungen. Die App erinnert zusätzlich selbst 14, 7 und 1 Tag vorher.</p></form>

<?php elseif ($tab === 'gameserver' || $tab === 'speicher'): require_once __DIR__ . '/inc/modules/gsantrag.php'; require_once __DIR__ . '/inc/modules/pellimits.php'; require_once __DIR__ . '/inc/modules/upload.php'; $gk = $tab; $gp = gsa_profile($me)[$gk]; $gg = $gp['grant']; $go = $gp['open']; $gl = $gp['last']; $gcfg = $gk === 'gameserver' ? plim_config() : null; ?>
<?php if ($gk === 'gameserver'): $gtier = $gg && isset(GSA_TIERS[(string)$gg['tier']]) ? (string)$gg['tier'] : 'genehmigt'; $gpanel = sitenav_service_urls()['panel'] ?? ''; ?>
<div class="me-card"><h3><?= gn_img('ghostservers', 22) ?> Gameserver</h3>
<p class="muted">Eigene Server im Gameserver-Panel gibt es nur auf Antrag und nach Genehmigung – nicht für Geld. Wer sich im Panel anmeldet, kann auch ohne eigenen Server eingeladene Server bedienen.</p>
<?php if ($gg): ?><p class="ok">✓ <b>Genehmigt</b><?php echo (int)$gg['decided_at'] ? ' seit ' . e(date('d.m.Y', (int)$gg['decided_at'])) : ''; ?> – du kannst im Panel einen Server anlegen.</p>
<p>Deine Grenzen (Stufe „<?php echo e(PLIM_TIERS[$gtier]); ?>“): <b><?php echo e(plim_tier_text($gcfg['tiers'][$gtier])); ?></b></p>
<?php if ($gpanel !== ''): ?><p><a class="btn btn-gold" href="<?php echo e($gpanel); ?>" target="_blank" rel="noopener noreferrer">Zum Gameserver-Panel ↗</a></p><?php endif; ?>
<p class="muted">Die Genehmigung kann bei Missbrauch zurückgezogen werden; deine eigenen Server werden dann gesperrt, aber nicht gelöscht. Bei einer Sperre deines Kontos gilt dasselbe, bis die Sperre endet.</p>
<?php elseif ($go): ?><p><b>Dein Antrag ist offen</b> (<?php echo $go['status'] === 'warteliste' ? 'Warteliste, Platz ' . (int)gsa_wait_pos($go) : 'wird geprüft'; ?>) – gestellt am <?php echo e(date('d.m.Y', (int)$go['created'])); ?>.</p>
<p class="muted">Spiel: <span data-no-i18n><?php echo e($go['game']); ?></span></p><p class="gsa-why" data-no-i18n><?php echo e($go['reason']); ?></p>
<form method="POST" class="me-row"><input type="hidden" name="tab" value="gameserver"><input type="hidden" name="action" value="gsa_cancel"><input type="hidden" name="id" value="<?php echo (int)$go['id']; ?>"><button class="btn btn-sm">Antrag zurückziehen</button></form>
<?php else: ?><?php if ($gl): ?><p class="<?php echo $gl['status'] === 'abgelehnt' ? 'bad' : 'muted'; ?>"><?php echo $gl['status'] === 'abgelehnt' ? 'Dein letzter Antrag wurde abgelehnt' : 'Deine Genehmigung wurde zurückgezogen'; ?><?php echo (string)$gl['note'] !== '' ? ': ' : '.'; ?><span data-no-i18n><?php echo e($gl['note']); ?></span></p><?php endif; ?>
<?php if ($gp['block']): ?><p class="bad"><?php echo e($gp['block']); ?></p><?php elseif ($gp['wait']): ?><p class="muted"><?php echo e($gp['wait']); ?></p><?php else: ?>
<p class="muted">Du hast noch keinen Gameserver. Leistung nach Genehmigung: <b><?php echo e(plim_tier_text($gcfg['tiers']['genehmigt'])); ?></b>.<?php echo gsa_free() <= 0 ? ' Alle Plätze sind gerade vergeben – dein Antrag käme auf die Warteliste.' : ''; ?></p><?php endif; ?>
<?php endif; ?></div>
<?php if (!$gg && !$go && !$gp['block'] && !$gp['wait']): ?>
<form method="POST" class="me-card"><input type="hidden" name="tab" value="gameserver"><input type="hidden" name="action" value="gsa_request"><input type="hidden" name="kind" value="gameserver"><h3><?= gn_img('ghostpad', 22) ?> Antrag stellen</h3>
<div class="me-row"><label for="gsaGame">Spiel</label><input type="text" id="gsaGame" name="game" maxlength="<?php echo GSA_GAME_MAX; ?>" required autocomplete="off" data-no-i18n></div>
<div class="me-row"><label for="gsaWhy">Kurze Begründung (höchstens <?php echo GSA_REASON_MAX; ?> Zeichen)</label><textarea id="gsaWhy" name="reason" rows="4" minlength="<?php echo GSA_REASON_MIN; ?>" maxlength="<?php echo GSA_REASON_MAX; ?>" required style="flex:1;min-width:240px"></textarea></div>
<p class="muted">Regeln:</p><ul class="muted"><?php foreach (GSA_RULES['gameserver'] as $gr): ?><li><?php echo e($gr); ?></li><?php endforeach; ?></ul>
<div class="me-row"><label class="check" for="gsaRules" style="min-width:0"><input type="checkbox" id="gsaRules" name="rules" value="1" required> Ich habe die Regeln gelesen und bestätige sie.</label></div>
<div class="me-row"><button class="btn btn-gold">Antrag senden</button></div></form>
<?php endif; ?>
<?php else: ?>
<div class="me-card"><h3><?= gn_img('backup', 22) ?> Mehr Speicher</h3>
<p class="muted">Mehr Speicher für GhostPad (CryptPad) und ein größeres Upload-Kontingent gibt es nur auf Antrag und nach Genehmigung – nicht für Geld.</p>
<?php if ($gg): ?><p class="ok">✓ <b>Genehmigt</b><?php echo (int)$gg['decided_at'] ? ' seit ' . e(date('d.m.Y', (int)$gg['decided_at'])) : ''; ?></p>
<p>GhostPad (CryptPad): <b><?php echo e(docs_fmt_mb(docs_supporter_mb())); ?></b> – trag dafür unter <a href="me.php?tab=docs">Dokumente</a> deinen CryptPad-Schlüssel ein. Uploads: <b><?php echo e(docs_fmt_mb(gsa_upload_mb())); ?></b> Kontingent.</p>
<?php elseif ($go): ?><p><b>Dein Antrag ist offen</b> – gestellt am <?php echo e(date('d.m.Y', (int)$go['created'])); ?>.</p><p class="gsa-why" data-no-i18n><?php echo e($go['reason']); ?></p>
<form method="POST" class="me-row"><input type="hidden" name="tab" value="speicher"><input type="hidden" name="action" value="gsa_cancel"><input type="hidden" name="id" value="<?php echo (int)$go['id']; ?>"><button class="btn btn-sm">Antrag zurückziehen</button></form>
<?php else: ?><p class="muted">Normal: Dokumente <?php echo e(docs_quota_mb() > 0 ? docs_fmt_mb(docs_quota_mb()) : 'Standard der Instanz'); ?> · Uploads <?php echo e(docs_fmt_mb(upl_settings()['quota_mb'])); ?>. Mit Genehmigung: Dokumente <?php echo e(docs_fmt_mb(docs_supporter_mb())); ?> · Uploads <?php echo e(docs_fmt_mb(gsa_upload_mb())); ?>.</p>
<?php if ($gl): ?><p class="<?php echo $gl['status'] === 'abgelehnt' ? 'bad' : 'muted'; ?>"><?php echo $gl['status'] === 'abgelehnt' ? 'Dein letzter Antrag wurde abgelehnt' : 'Deine Genehmigung wurde zurückgezogen'; ?><?php echo (string)$gl['note'] !== '' ? ': ' : '.'; ?><span data-no-i18n><?php echo e($gl['note']); ?></span></p><?php endif; ?>
<?php if ($gp['block']): ?><p class="bad"><?php echo e($gp['block']); ?></p><?php elseif ($gp['wait']): ?><p class="muted"><?php echo e($gp['wait']); ?></p><?php endif; ?><?php endif; ?></div>
<?php if (!$gg && !$go && !$gp['block'] && !$gp['wait']): ?>
<form method="POST" class="me-card"><input type="hidden" name="tab" value="speicher"><input type="hidden" name="action" value="gsa_request"><input type="hidden" name="kind" value="speicher"><h3><?= gn_img('ghostpad', 22) ?> Antrag stellen</h3>
<div class="me-row"><label for="gsaWhy">Kurze Begründung (höchstens <?php echo GSA_REASON_MAX; ?> Zeichen)</label><textarea id="gsaWhy" name="reason" rows="4" minlength="<?php echo GSA_REASON_MIN; ?>" maxlength="<?php echo GSA_REASON_MAX; ?>" required style="flex:1;min-width:240px"></textarea></div>
<p class="muted">Regeln:</p><ul class="muted"><?php foreach (GSA_RULES['speicher'] as $gr): ?><li><?php echo e($gr); ?></li><?php endforeach; ?></ul>
<div class="me-row"><label class="check" for="gsaRules" style="min-width:0"><input type="checkbox" id="gsaRules" name="rules" value="1" required> Ich habe die Regeln gelesen und bestätige sie.</label></div>
<div class="me-row"><button class="btn btn-gold">Antrag senden</button></div></form>
<?php endif; ?>
<?php endif; ?>

<?php elseif ($tab === 'ghostmail'): require_once __DIR__ . '/inc/admin/mailreg_tab.php'; echo mrg_me_html($me, null, is_string($_GET['domain'] ?? null) ? $_GET['domain'] : ''); ?>

<?php elseif ($tab === 'kofi'): require_once __DIR__ . '/inc/modules/kofirole.php'; $kp = kr_profile($uid); $kcode = (string)($GLOBALS['kofi_new_code'] ?? ''); ?>
<div class="me-card"><h3><?= gn_img('unterstuetzen', 22) ?> Ko-fi-Supporter</h3>
<?php if ($kp['state'] === 'aktiv' && $kp['expires'] > time()): ?><p class="ok">✓ Dank-Abzeichen „Supporter“ bis <b><?php echo e(date('d.m.Y', $kp['expires'])); ?></b> – eine weitere Spende ab <?php echo e($kp['min']); ?> verlängert auf einen Monat ab dieser Spende.</p>
<?php elseif ($kp['state'] === 'vermerk' && $kp['expires'] > time()): ?><p>Deine Ko-fi-Spende ist bis <b><?php echo e(date('d.m.Y', $kp['expires'])); ?></b> vermerkt (dein Konto behält seine Rollen unverändert).</p>
<?php elseif ($kp['state'] === 'abgelaufen'): ?><p class="muted">Dein Dank-Abzeichen ist abgelaufen. Mit einer neuen Spende ab <?php echo e($kp['min']); ?> bekommst du es wieder für einen Monat.</p>
<?php else: ?><p class="muted">Spende ab <?php echo e($kp['min']); ?> = 1 Monat Dank-Rolle „Supporter“, ohne Gegenleistung (Beträge in Euro; andere Währungen prüft die Besitzerin von Hand).</p><?php endif; ?>
<p class="muted"><b>Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung.</b> Auf der Webseite gibt es keine Vorteile für Supporter, alle haben dieselben Funktionen. Gameserver und mehr Speicher gibt es nur auf Antrag: <a href="me.php?tab=gameserver">Gameserver</a> · <a href="me.php?tab=speicher">Mehr Speicher</a>.</p>
<p class="muted"><b>Dankeschön auf Discord:</b> eigene Supporter-Rolle und ein eigener Kanal für Supporter – freiwillig von uns, ohne Anspruch darauf. Dafür Discord mit deinem Konto verknüpfen und „Supporter-Rolle (Discord)“ freigeben: <a href="me.php?tab=privacy">Datenschutz</a>. Ohne deine Freigabe erfährt dort niemand, dass du unterstützt.</p>
<?php if ($kp['linked']): ?><p class="muted">Deine Ko-fi-E-Mail ist verknüpft (wir speichern nur eine Prüfsumme, nie die Adresse) – weitere Spenden werden automatisch zugeordnet.</p><?php endif; ?>
</div>
<div class="me-card" id="kofi-link"><h3><?= gn_img('linksammlung', 22) ?> Ko-fi verknüpfen</h3>
<?php if ($kcode !== ''): ?><p>Dein Code (nur jetzt sichtbar, gültig bis <?php echo e(date('d.m.Y', time() + KR_CODE_DAYS * 86400)); ?>, einmal verwendbar):</p>
<p style="font-size:1.4rem;letter-spacing:2px"><code data-no-i18n><?php echo e($kcode); ?></code></p>
<ol class="muted"><li>Bei Ko-fi ab <?php echo e($kp['min']); ?> spenden.</li><li>Den Code <b>in die Ko-fi-Nachricht schreiben</b> (am besten „privat“ – dann sieht ihn niemand sonst).</li><li>Fertig: Die Rolle kommt mit der Zahlung, spätere Spenden werden über deine Ko-fi-E-Mail (nur als Prüfsumme) zugeordnet.</li></ol>
<?php else: ?><p class="muted">Erzeuge einen Code und schreib ihn in die Nachricht deiner Ko-fi-Zahlung – so wird sie sicher deinem Konto zugeordnet (nie über den Namen). <?php echo $kp['code_until'] ? 'Ein Code ist noch gültig bis ' . e(date('d.m.Y', $kp['code_until'])) . ' – ein neuer ersetzt ihn.' : ''; ?></p><?php endif; ?>
<form method="POST" class="me-row"><input type="hidden" name="tab" value="kofi"><input type="hidden" name="action" value="kofi_code"><button class="btn btn-gold"><?= gn_ui('herz') ?> <?php echo $kcode !== '' || $kp['code_until'] ? 'Neuen Code erzeugen' : 'Ko-fi verknüpfen'; ?></button></form>
<?php if ($kp['linked'] || $kp['code_until']): ?><form method="POST" class="me-row"><input type="hidden" name="tab" value="kofi"><input type="hidden" name="action" value="kofi_unlink"><button class="btn btn-sm">Verknüpfung lösen</button></form><?php endif; ?>
<p class="muted">Was gespeichert wird, steht in der <a href="datenschutz.php">Datenschutzerklärung</a> (Abschnitt Ko-fi).</p></div>

<?php elseif ($tab === 'docs'): $dk = docs_key_get($uid); [$dmb, $dtxt, $dsup] = docs_storage_for($uid); $dhost = docs_host(); ?>
<div class="me-card"><h3><?= gn_img('ghostpad', 22) ?> GhostPad (CryptPad) – Speicher</h3>
<p>Speicher: <b><?php echo e($dtxt); ?></b></p>
<p class="muted"><?php echo $dsup ? 'Dein Antrag auf mehr Speicher ist genehmigt. Damit der größere Speicher in CryptPad ankommt, trag unten den öffentlichen Schlüssel deines CryptPad-Kontos ein.' : 'Mehr Speicher gibt es auf Antrag (nicht für Geld): unter „Mehr Speicher“ stellst du den Antrag; nach der Genehmigung trägst du unten deinen CryptPad-Schlüssel ein.'; ?> <a href="me.php?tab=speicher">Mehr Speicher</a></p></div>
<form method="POST" class="me-card" id="docs-key"><input type="hidden" name="tab" value="docs"><input type="hidden" name="action" value="docs_key_save"><h3><?= gn_img('passwort', 22) ?> CryptPad-Schlüssel</h3>
<p class="muted">CryptPad kennt dein Konto nur über den <b>öffentlichen Signaturschlüssel</b> – die Webseite sieht ihn nicht von selbst. So findest du ihn: in CryptPad oben rechts auf dein Konto ▸ <b>Einstellungen</b> ▸ <b>Konto</b> ▸ „Öffentlicher Signaturschlüssel“ kopieren. Er sieht so aus: <code data-no-i18n>[name@<?php echo e($dhost); ?>/…=]</code>. Der Schlüssel ist öffentlich und gibt keinen Zugriff auf deine Dokumente.</p>
<?php if ($dk !== ''): ?><p>Gespeichert: <code data-no-i18n><?php echo e($dk); ?></code></p><?php endif; ?>
<div class="me-row"><label for="docs_key">Öffentlicher Signaturschlüssel</label><input type="text" id="docs_key" name="docs_key" maxlength="400" autocomplete="off" spellcheck="false" placeholder="[name@<?php echo e($dhost); ?>/…=]" data-no-i18n></div>
<div class="me-row"><button class="btn btn-gold">Speichern</button></div></form>
<?php if ($dk !== ''): ?><form method="POST" class="me-card"><input type="hidden" name="tab" value="docs"><input type="hidden" name="action" value="docs_key_clear"><p class="muted">Schlüssel entfernen: Dein Konto bekommt dann wieder den normalen Speicher.</p><button class="btn btn-sm">Schlüssel löschen</button></form><?php endif; ?>

<?php elseif ($tab === 'push'): require_once __DIR__ . '/inc/modules/ghostpush_view.php'; gpush_me_view($me, $gpNeu); ?>
<script src="assets/js/qr.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/qr.js'); ?>"></script><script src="assets/js/ghostpush.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/ghostpush.js'); ?>" defer></script>

<?php elseif ($tab === 'privacy'): $pv = me_privacy($uid); $pf = fn($do, $label, $cls = '', $extra = '') => '<form method="POST" style="display:inline"><input type="hidden" name="tab" value="privacy"><input type="hidden" name="action" value="priv"><input type="hidden" name="do" value="' . $do . '">' . $extra . '<button class="btn btn-sm ' . $cls . '">' . $label . '</button></form>'; ?>
<div class="me-card"><h3><?= gn_img('moderation', 22) ?> Datenschutz-Center</h3><p class="muted">Alles, was mit deinen Daten passiert, an einem Ort – mit Sofort-Knöpfen. Keine Werbe- oder Tracking-Cookies; nur ein Sitzungs-Cookie für die Anmeldung.</p>
<table class="me-priv">
<tr><td>Öffentliches Profil</td><td><?php echo $pv['public'] ? '<b>sichtbar</b> unter <a href="u/' . e(rawurlencode($pv['slug'])) . '">/u/' . e($pv['slug']) . '</a>' : 'aus – niemand sieht ein Profil'; ?></td><td><?php echo $pv['public'] ? $pf('public_off', 'Ausschalten') : '<a class="btn btn-sm" href="me.php?tab=profile">Einstellen</a>'; ?></td></tr>
<?php $pvw = $pv['watches'] ?? []; $pvn = count($pv['devices']) + count($pvw); ?>
<tr><td>Verbundene Geräte (VRC Nexus &amp; Uhren)</td><td><?php echo $pvn ? $pvn . ' Gerät(e) mit Zugriff' : 'keine'; ?></td><td><?php echo $pvn ? $pf('devices_all', 'Alle entfernen', 'btn-danger') : ''; ?></td></tr>
<?php foreach ($pv['devices'] as $dv): ?><tr class="sub"><td>↳ <?php echo e($dv['name']); ?></td><td class="muted"><?php echo e(trim(($dv['platform'] ?? '') . ' ' . ($dv['version'] ?? ''))); ?> · <?php echo $dv['last_seen'] ? 'zuletzt ' . e(date('d.m.Y H:i', (int)$dv['last_seen'])) : 'nie benutzt'; ?></td><td><?php echo $pf('device_revoke', 'Entfernen', '', '<input type="hidden" name="id" value="' . (int)$dv['id'] . '">'); ?></td></tr><?php endforeach; ?>
<?php foreach ($pvw as $wd): ?><tr class="sub"><td>↳ <span data-no-i18n><?php echo e($wd['name']); ?></span></td><td class="muted">Uhr · nur Fluffogotchi · <?php echo $wd['last_used'] ? 'zuletzt ' . e(date('d.m.Y H:i', (int)$wd['last_used'])) : 'nie benutzt'; ?></td><td><?php echo $pf('watch_revoke', 'Trennen', '', '<input type="hidden" name="id" value="' . (int)$wd['id'] . '">'); ?></td></tr><?php endforeach; ?>
<?php $apps = []; foreach ($pv['apps'] ?? [] as $g) $apps[(int)$g['app_id']] = $g; ?>
<tr><td>Verbundene Apps</td><td><?php echo $apps ? count($apps) . ' App(s) mit „Mit GhostID anmelden“' : 'keine'; ?></td><td><?php echo $apps ? $pf('apps_all', 'Alle trennen', 'btn-danger') : ''; ?></td></tr>
<?php foreach ($apps as $g): ?><tr class="sub"><td>↳ <span data-no-i18n><?php echo e($g['name']); ?></span></td><td class="muted"><?php echo e(str_replace(',', ', ', $g['scopes'])); ?> · seit <?php echo e(date('d.m.Y', (int)$g['created'])); ?><?php echo $g['last_used'] ? ' · zuletzt ' . e(date('d.m.Y H:i', (int)$g['last_used'])) : ''; ?></td><td><?php echo $pf('app_revoke', 'Trennen', '', '<input type="hidden" name="app" value="' . (int)$g['app_id'] . '">'); ?></td></tr><?php endforeach; ?>
<?php $mccs = $pv['mcc'] ?? []; ?>
<tr><td>Claude-Konnektoren</td><td><?php echo $mccs ? count($mccs) . ' Verbindung(en) aus Claude (MCP)' : 'keine'; ?></td><td><?php echo $mccs ? $pf('mcc_all', 'Alle Claude-Zugriffe widerrufen', 'btn-danger') : ''; ?></td></tr>
<?php foreach ($mccs as $mc): ?><tr class="sub"><td>↳ <span data-no-i18n><?php echo e($mc['client_name']); ?></span></td><td class="muted"><?php echo e(trim((MCC_ENDPOINTS[$mc['endpoint']][0] ?? '') . ' ' . (MCC_ENDPOINTS[$mc['endpoint']][1] ?? '')) . ' /mcp/' . $mc['endpoint']); ?> · <?php echo e($mc['scopes']); ?> · seit <?php echo e(date('d.m.Y', $mc['since'])); ?><?php echo $mc['last_used'] ? ' · zuletzt ' . e(date('d.m.Y H:i', $mc['last_used'])) : ''; ?></td><td><?php echo $pf('mcc_revoke', 'Trennen', '', '<input type="hidden" name="tag" value="' . e($mc['tag']) . '">'); ?></td></tr><?php endforeach; ?>
<?php if (in_array('mail.mcp', (array)$me['permissions'], true)): require_once __DIR__ . '/inc/modules/mcpconn.php'; ?><tr class="sub"><td>↳ GhostMail für Claude</td><td class="muted">Adresse <code data-no-i18n><?php echo e(mcc_resource('mail')); ?></code> in Claude unter Einstellungen → Konnektoren eintragen – nur dein eigenes Postfach; Claude liest und legt höchstens Entwürfe an, sendet nie. <a href="api.php#claude-mail">Mehr</a></td><td></td></tr><?php endif; ?>
<tr><td>Angemeldete Sitzungen</td><td><?php echo (int)$pv['sessions']; ?> Sitzung(en) auf deinen Geräten</td><td><?php echo $pv['sessions'] > 1 ? $pf('sessions_others', 'Andere abmelden') : ''; ?></td></tr>
<tr><td>Webhooks</td><td><?php echo $pv['hooks'] ? $pv['hooks'] . ' Adresse(n) bekommen Nachrichten' : 'keine'; ?></td><td><?php echo $pv['hooks'] ? $pf('hooks_off', 'Alle entfernen') : ''; ?></td></tr>
<tr><td>VRChat-Verbindung der Website</td><td><?php echo $pv['vrchat'] ? 'verbunden (Sitzungs-Cookie verschlüsselt gespeichert, kein Passwort)' : 'nicht verbunden'; ?></td><td><?php echo $pv['vrchat'] ? '<a class="btn btn-sm" href="vrcx.php">Verwalten</a>' : ''; ?></td></tr>
<?php $nlp = $pv['newsletter'] ?? null; ?><tr><td>Newsletter</td><td><?php echo $nlp ? ($nlp['status'] === 'active' ? 'angemeldet' : 'wartet auf Bestätigung') . ' mit <code data-no-i18n>' . e($nlp['email']) . '</code>' : 'nicht angemeldet'; ?></td><td><?php echo $nlp ? $pf('newsletter_off', 'Abbestellen') : '<a class="btn btn-sm" href="me.php?tab=notes#newsletter">Abonnieren</a>'; ?></td></tr>
<tr><td>Kollab-Gesuche</td><td><?php echo (int)($pv['collab'] ?? 0) ? (int)$pv['collab'] . ' offene(s) Gesuch(e)' : 'keine offenen'; ?></td><td><?php echo (int)($pv['collab'] ?? 0) ? $pf('collab_close', 'Alle schließen') : ''; ?> <a class="btn btn-sm" href="collab.php?mine=1">Verwalten</a></td></tr>
<?php $fbp = $pv['feedback'] ?? ['items' => 0, 'votes' => 0]; ?><tr><td>Rückmeldungen</td><td><?php echo ($fbp['items'] || $fbp['votes']) ? (int)$fbp['items'] . ' Meldung(en), ' . (int)$fbp['votes'] . ' Stimme(n)' : 'keine'; ?></td><td><?php echo ($fbp['items'] || $fbp['votes']) ? $pf('feedback_delete', 'Alle löschen', 'btn-danger') : ''; ?> <a class="btn btn-sm" href="feedback.php?mine=1">Ansehen</a></td></tr>
<?php if ($gch = $pv['gchat'] ?? null): ?><tr><td>Browser-Chat</td><td><?php echo (int)$gch['devices']; ?> Browser-Gerät(e), <?php echo (int)$gch['backups']; ?> verschlüsselte Sicherung(en)<br><span class="muted small">Gelöscht werden die Browser-Geräte samt noch nicht abgeholten Nachrichten an sie, alle Sicherungen und die Anmeldungen auf der Chat-Adresse. Geräte der App, gesendete Anhänge und ein Vermerk über die Entfernung bleiben. Der Verlauf in deinem Browser bleibt dort, bis du die Website-Daten löschst. In den Server-Sicherungen sind die Daten noch bis zu 14 Tage enthalten.</span></td><td><form method="POST" style="display:inline"><input type="hidden" name="tab" value="privacy"><input type="hidden" name="action" value="priv"><input type="hidden" name="do" value="gchat_erase"><label style="display:block;min-height:28px"><input type="checkbox" name="confirm" value="1" required> Ja, endgültig löschen</label><button class="btn btn-sm btn-danger">Chat-Sicherungen und Geräte löschen</button></form></td></tr><?php endif; ?>
<?php $crp = $pv['chatrooms'] ?? null; if ($crp !== null): ?><tr><td>Chaträume (VRC Nexus)</td><td><?php echo $crp ? (int)$crp . ' eigene Nachricht(en) – Community-Chat, nicht Ende-zu-Ende-verschlüsselt; im Daten-Download enthalten' : 'keine Nachrichten'; ?></td><td><?php echo $crp ? $pf('rooms_delete', 'Alle löschen', 'btn-danger') : ''; ?></td></tr><?php endif; ?>
<?php $dcp = $pv['discord'] ?? null; if ($dcp && $dcp['linked']): ?><tr><td>Discord-Abgleich</td><td><?php echo $dcp['sync'] ? '<b>an</b> – der GhostNode-Bot darf deine Rollen abgleichen (Supporter, VRChat-Gruppe), nur auf Servern mit eingeschaltetem Abgleich' : 'aus – der Bot und das Gruppenkonto ändern bei dir keine Rollen'; ?></td><td><?php echo $pf($dcp['sync'] ? 'dc_sync_off' : 'dc_sync_on', $dcp['sync'] ? 'Abschalten' : 'Einschalten'); ?></td></tr>
<tr><td>Online in VRChat (Discord)</td><td><?php echo $dcp['online'] ? '<b>freigegeben</b> – <code>/wer-online</code> zeigt, dass du gerade in VRChat bist (nur ja/nein, nie Welt oder Instanz)' : 'nicht freigegeben (Standard)'; ?></td><td><?php echo $pf($dcp['online'] ? 'dc_online_off' : 'dc_online_on', $dcp['online'] ? 'Nicht mehr zeigen' : 'Freigeben'); ?></td></tr>
<tr><td>Supporter-Rolle (Discord)</td><td><?php echo $dcp['supporter'] ? '<b>freigegeben</b> – auf von der Besitzerin freigegebenen Discord-Servern bekommst du die Supporter-Rolle und den Supporter-Kanal (zeigt öffentlich, dass du unterstützt)' : 'nicht freigegeben (Standard) – niemand auf Discord erfährt, ob du unterstützt'; ?></td><td><?php echo $pf($dcp['supporter'] ? 'dc_supporter_off' : 'dc_supporter_on', $dcp['supporter'] ? 'Nicht mehr zeigen' : 'Freigeben'); ?></td></tr>
<tr><td>Warnlisten-Hinweis (Discord)</td><td><?php echo $dcp['warn'] ? '<b>erlaubt</b> – stehst du sichtbar auf der Nexus-Warnliste, bekommt der Mod-Kanal freigegebener Discord-Server beim Beitritt einen Hinweis (nur Grund und Anzahl, nie Melder oder Beweise)' : 'widersprochen – kein Hinweis an Discord-Mod-Kanäle' . ($dcp['sync'] ? '' : ' (auch durch den abgeschalteten Rollen-Abgleich)'); ?></td><td><?php echo $dcp['sync'] ? $pf($dcp['warn'] ? 'dc_warn_off' : 'dc_warn_on', $dcp['warn'] ? 'Widersprechen' : 'Erlauben') : ''; ?></td></tr><?php endif; ?>
<tr><td>Cookies</td><td>nur das Sitzungs-Cookie (und „angemeldet bleiben“, wenn gewählt) – kein Tracking, keine Werbung, keine Dritt-Cookies</td><td></td></tr>
</table></div>
<style>.me-priv{width:100%;border-collapse:collapse;font-size:.9rem}.me-priv td{border-bottom:1px solid var(--border-color);padding:8px;vertical-align:top}.me-priv td:first-child{white-space:nowrap;font-weight:600}.me-priv tr.sub td{font-size:.82rem;padding-left:22px}.me-priv td:last-child{text-align:right;white-space:nowrap}@media(max-width:600px){.me-priv,.me-priv tbody,.me-priv tr,.me-priv td{display:block;width:100%;box-sizing:border-box}.me-priv td:first-child{white-space:normal;border-bottom:0;padding-bottom:0}.me-priv td:last-child{text-align:left;white-space:normal}.me-priv tr.sub td{padding-left:8px}}</style>
<div class="me-card"><h3><?= gn_img('assets', 22) ?> Meine Daten</h3><p class="muted">Alles, was die Webseite zu deinem Konto speichert, als JSON-Datei – ohne Passwort-Prüfsumme und ohne Zwei-Faktor-Geheimnis.</p>
<a class="btn" href="me.php?export=1">Daten herunterladen</a></div>
<form method="POST" class="me-card" onsubmit="return confirm('<?php require_once __DIR__ . '/inc/modules/konto_dienste.php'; echo kdl_automatisch() ? 'Konto und alle Konten in den Diensten wirklich endgültig löschen?' : 'Konto wirklich endgültig löschen?'; ?>')"><input type="hidden" name="tab" value="privacy"><input type="hidden" name="action" value="delete"><h3 style="color:var(--accent-red)"><?= gn_img('loeschen', 22) ?> Konto löschen</h3>
<p class="muted">Löscht dein Konto auf der Webseite endgültig: Profil, Einstellungen, Sitzungen, Beiträge, Nachrichten, Alben, Marktplatz-Einträge und die VRChat-Verbindung. Das lässt sich nicht rückgängig machen.</p>
<ul class="muted small"><li>Haben andere auf einen Beitrag geantwortet, bleiben ihre Antworten; dein Beitrag wird zu „Beitrag gelöscht“ ohne Namen.</li>
<li>Clubs und Community-Räume gehen an ein anderes Mitglied. Gibt es keins, werden sie gelöscht.</li>
<li>Protokolle bleiben ohne deinen Namen und ohne IP-Adresse. Bestehende Sperren bleiben wirksam.</li>
</ul>
<?php $kdv = kdl_vorschau($uid); ?>
<?php $kdh = kdl_bedenkzeit(); if (kdl_automatisch()):   /* „innerhalb eines Monats“ nur, wenn Schalter UND Server-Freigabe für alle gelten */ ?>
<p><b>Auch deine Konten in den angeschlossenen Diensten werden gelöscht.</b> <span class="muted"><?php echo $kdh ? 'Das passiert automatisch frühestens nach ' . $kdh . ' Stunden, spätestens innerhalb eines Monats.' : 'Das passiert automatisch, spätestens innerhalb eines Monats.'; ?></span></p>
<?php elseif (kdl_an()):   /* Schalter an, aber Freigabe fehlt oder nur Probelauf */ ?>
<p>GhostSocials sperrt dein Konto dort. Gelöscht wird es, sobald das Team die Löschung freigibt. Auch in den anderen Diensten (z. B. GhostPictures, GhostChat, GhostCloud, GhostMail) wird es zuerst stillgelegt und nach der Freigabe gelöscht.</p>
<?php else: ?>
<p>GhostSocials löscht dein Konto dort nach 30 Tagen. In den anderen Diensten (z. B. GhostPictures, GhostChat, GhostCloud, GhostMail) wird es nur stillgelegt – die Daten dort löscht das Team auf Anfrage.</p>
<?php if (kdl_sozial_selbst()): ?><p><b>Ausnahme GhostSocials:</b> <span class="muted">GhostSocials sperrt dein Konto dort sofort und löscht es selbst nach 30 Tagen, ohne weitere Freigabe. Diese Löschung lässt sich über die Bedenkzeit nicht stoppen.</span></p><?php endif; ?>
<p class="muted">Die Löschung in den anderen Diensten wird vorgemerkt. Das Team entscheidet darüber, von selbst passiert dort nichts.</p>
<?php endif; ?>
<?php if ($kdh && kdl_an()): ?><p class="muted">Überlegst du es dir in den ersten <?php echo $kdh; ?> Stunden anders, kann das Team die Löschung in den Diensten noch stoppen. Dein GhostNode-Konto selbst bleibt trotzdem gelöscht.</p><?php endif; ?>
<ul class="small"><?php foreach ($kdv as $kd): ?>
<li><b data-no-i18n><?php echo e($kd['name']); ?></b><?php if ($kd['adressen']): ?> <code data-no-i18n><?php echo e(implode(', ', $kd['adressen'])); ?></code><?php endif; ?>: <span><?php echo e($kd['text']); ?></span><?php echo $kd['genutzt'] ? '' : ' <span class="muted">(falls du dort ein Konto hast)</span>'; ?></li><?php endforeach; ?>
<li>Das gilt für alle Dienste, in denen du dich mit deiner GhostID angemeldet hast.</li></ul>
<p class="muted small">Sichere vorher, was du behalten willst: Dateien, Kalender und Kontakte aus der GhostCloud, Mails aus deinem Postfach und Dokumente aus GhostPad. Kopien auf fremden Servern (z. B. geteilte Beiträge im Fediverse) können wir nicht zurückholen; in unseren Sicherungen verschwinden die Daten mit deren Ablauf. Dein Benutzername und deine Mail-Adressen bleiben 12 Monate gesperrt, damit sie niemand übernimmt.</p>
<?php if (!empty($me['role_is_system'])): ?><p class="muted">Das Besitzer-Konto kann nicht gelöscht werden.</p><?php else: ?>
<div class="me-row"><label>Benutzername zur Bestätigung</label><input type="text" name="confirm" autocomplete="off" required></div>
<?php if ((string)(user_load($uid)['password_hash'] ?? '') !== ''): ?><div class="me-row"><label>Passwort</label><input type="password" name="password" autocomplete="current-password" required></div><?php endif; ?>
<button class="btn" style="border-color:var(--accent-red);color:var(--accent-red)">Endgültig löschen</button><?php endif; ?></form>
<?php endif; ?>
</div>
<script src="assets/js/me-ghostid.js" defer></script>
</body></html>
