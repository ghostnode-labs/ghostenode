<?php
/**
 * Nexus-Konto – Schnittstelle für die VRC-Nexus-App und Verwaltung für Admins.
 * <title>Nexus-Konten</title>
 *
 * App (JSON, ohne Sitzung/Cookies; die Aktion steht in ?act=… oder – wie früher – in ?a=…):
 *   POST nexusacct.php?act=link_gn  Authorization: Bearer gno_…  {"vrc_id","device"?}  → {"token","account"}
 *        Besitzerin 2026-12-11 – der EINZIGE Weg: GhostID-Anmeldung der App (eingebaute App „GhostNode Apps“, Recht „read“). Die
 *        VRChat-ID kommt nur aus dem VRChat-Konto, das dieser Benutzer auf der Webseite verbunden hat; „vrc_id“ dient nur zum Abgleich.
 *        Fehler: 401/403 mit "gn_login":true (Token fehlt/ungültig/falsche App), 409 mit "need_vrc" (kein VRChat verbunden, "url"),
 *        "mismatch" (andere VRChat-ID) oder "ambiguous" (ID an mehreren GhostIDs), 403 gesperrt, 429 Bremse.
 *   POST nexusacct.php?act=link_start | act=link_finish | a=code | a=verify → 410 (Bio-Prüfung abgeschaltet, deutscher Hinweis)
 *   POST nexusacct.php?a=register  → 410 mit deutschem Hinweis (Verbinden ohne Nachweis ist abgeschaltet)
 *   POST nexusacct.php?a=me       {"token"}                     → {"account":{…},"devices":[…]}
 *   POST nexusacct.php?a=nsfw     {"token","on":true|false}     → {"account":{…}}              (nur mit Verified 18+)
 *   POST nexusacct.php?a=private  {"token","on":true|false}     → {"account":{…,"private":bool}}  (9.4 Ein-Klick-Privat, inc/modules/adult94.php)
 *   POST nexusacct.php?a=age      {"token","status"}            → {"account":{…}}  (9.4: wird ignoriert – 18+ nur über me.php#age)
 *   POST nexusacct.php?a=recheck  {"token"}                     → {"account":{…}}
 *   POST nexusacct.php?a=peer     {"token","uid"}              → {"nsfw":bool,"known":bool}  (nur mit eigener Freigabe und nur für Personen
 *        mit Bezug zum Fragenden – sonst nsfw:false, known:false; Bremse je Konto)
 *   POST nexusacct.php?a=peer_allow {"token","uids":[…],"on"?}  → {"ok":true}  (Freigabeliste der App melden: diese Personen dürfen meinen Stand sehen)
 *   POST nexusacct.php?a=logout   {"token","device"?}
 *   POST nexusacct.php?a=g18_remote {"token"}                  → {"mine":[{id,status,ready,pub,cap,expires,from,name}…],"rmax"}
 *        🔞 Ghost18 E6: eigene eingehende Fernsteuer-Freigaben für den App-Empfang (inc/modules/ghost18remote.php: g18r_app_incoming);
 *        ohne Zugang (GhostID-Gerät, Verified 18+, NSFW, Tor, Einwilligung, Not-Aus) 403 – die App leert dann ihre Liste.
 *   a=me (und nsfw/private/recheck): "account" enthält "adult_pp":true nur, wenn das 18++-Tor der verbundenen GhostID offen ist.
 *   POST nexusacct.php?a=live_who {"token","scope":"push"} + Kopf X-GhostNode-Live → {"box":"<64 hex>"}
 *        9.2: nur für den Live-Dienst (apps/nexus-live, Push-Verbindungen der Handy-App). Prüft nur, ob das Konto-Token gültig
 *        und nicht gesperrt ist – kein Verified 18+ (Push ist kein 18+-Dienst). Antwort nur der Briefkasten (Hash der VRChat-ID).
 * Webseite: GET nexusacct.php → Verwaltung (Recht „admin.access“): Dienst-Konto, Konten, Sperren.
 */
if (!isset($_GET['a']) && isset($_GET['act'])) $_GET['a'] = (string)$_GET['act'];   // 9.4: ?act=… gleichwertig zu ?a=…
require_once __DIR__ . '/inc/core/jsonguard.php'; if (isset($_GET['a'])) json_guard();
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexusacct.php';

if (isset($_GET['a'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $out = function (array $o, int $code = 200) { json_guard_clean(); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; };
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(['error' => 'Nur POST.'], 405);
    $a = (string)$_GET['a'];
    // 9.2: Prüfweg für Push-Verbindungen des Live-Dienstes – gemeinsamer Schlüssel (GN_LIVE_SECRET), Vergleich in konstanter Zeit.
    // Mit gültigem Schlüssel ohne IP-Bremse (alle Verbindungen kommen vom selben Dienst); ohne Schlüssel greift die normale Bremse.
    $live_secret = (string)getenv('GN_LIVE_SECRET');
    $is_live = $a === 'live_who' && strlen($live_secret) >= 32
        && hash_equals(hash('sha256', $live_secret), hash('sha256', (string)($_SERVER['HTTP_X_GHOSTNODE_LIVE'] ?? '')));
    if ($is_live) {
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true);
        if (!is_array($in) || ($in['scope'] ?? '') !== 'push') $out(['error' => 'Nur scope „push“.'], 400);
        try { $acc = nx_auth((string)($in['token'] ?? '')); }
        catch (NxError $e) { $out(['error' => $e->getMessage()], 401); }
        catch (Throwable $e) { error_log('nexusacct live_who: ' . $e->getMessage()); $out(['error' => 'Serverfehler.'], 500); }
        require_once __DIR__ . '/inc/modules/toybox.php';
        $out(['box' => tb_hash((string)$acc['vrc_id'])]);   // gleiche Kennung wie toyrelay.php?a=who, damit /notify beide erreicht
    }
    // Bremse pro IP; Code/Prüfen strenger (fragt VRChat ab)
    if (nw_rate_over(client_ip(), 60) || (in_array($a, ['code', 'verify', 'register', 'link_start', 'link_finish', 'link_gn'], true) && nw_rate_over('v|' . client_ip(), 10))) $out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);
    if (in_array($a, ['link_start', 'link_finish', 'code', 'verify'], true)) $out(['error' => NX_BIO_GONE, 'update_required' => true], 410);   // Besitzerin 2026-12-11: Bio-Prüfung ganz raus
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 8000), true);
    if (!is_array($in)) $out(['error' => 'JSON erwartet.'], 400);
    try {
        if ($a === 'register') $out(['error' => NX_REGISTER_GONE, 'update_required' => true], 410);   // 9.4: kein Verbinden ohne Nachweis
        if ($a === 'link_gn') {   // Besitzerin 2026-12-11: Verbinden nur über die GhostID (Token-Prüfung wie die Web-API)
            require_once __DIR__ . '/inc/modules/webapi.php';
            try { $key = wa_auth(); } catch (WaError $e) { $out(['error' => $e->getMessage() === 'Konto gesperrt.' ? 'Deine GhostID ist gesperrt.' : 'GhostID-Anmeldung ungültig oder widerrufen – bitte in der App neu anmelden.', 'gn_login' => $e->status === 401], $e->status); }
            $out(nx_link_gn($key, (string)($in['vrc_id'] ?? ''), (string)($in['device'] ?? '')));
        }
        if ($a === 'live_who') $out(['error' => 'Nur für den Live-Dienst.'], 403);
        $acc = nx_auth((string)($in['token'] ?? ''));
        $pp = fn(array $pub): array => nx_app_pp($acc) ? $pub + ['adult_pp' => true] : $pub;   // Ghost18 E6: 18++ nur mit offenem Tor, sonst weglassen
        switch ($a) {
            case 'me': nx_verified18($acc); $out(['account' => $pp(nx_public($acc)), 'devices' => nx_devices($acc)]);
            case 'nsfw': $out(['account' => $pp(nx_set_nsfw($acc, !empty($in['on'])))]);
            case 'private': {   // 9.4 Ein-Klick-Privat von einem Gerät (an breitet sich auf alle Geräte aus; aus nur bewusst)
                require_once __DIR__ . '/inc/modules/adult94.php';
                a94_private_person((int)($acc['_gn_uid'] ?? 0), !empty($in['on']), 'app', (string)$acc['vrc_id']);   // Person hinter dem Gerät: alle eigenen Kennungen
                $out(['account' => $pp(nx_public(nx_account((string)$acc['vrc_id'])))]);
            }
            case 'recheck': $out(['account' => $pp(nx_recheck($acc))]);
            case 'g18_remote': {   // 🔞 Ghost18 E6: Freigaben für den App-Empfang (Tor + Einwilligung in g18r_app_incoming)
                require_once __DIR__ . '/inc/modules/ghost18.php';
                try { $out(g18r_app_incoming($acc)); }
                catch (G18Error $e) { $out(['error' => $e->getMessage()], 403); }
            }
            case 'age': $out(['account' => nx_report_age($acc, ''), 'ignored' => true, 'msg' => '18+ bestätigst du auf der Webseite: Mein Bereich → „18+ über VRChat bestätigen“.']);   // 9.4: keine Selbstauskunft
            case 'peer': {
                // Darf die andere Person NSFW (z. B. Spielzeug-Fernsteuerung)? Nur mit eigener Freigabe, nur für Personen mit Bezug
                // zum Fragenden (9.4) und mit Bremse je Konto – sonst ließe sich der 18+-Stand beliebiger IDs abfragen.
                nx_require_nsfw($acc);
                if (nw_rate_over('peer|' . $acc['vrc_id'], 30)) $out(['error' => 'Zu viele Abfragen – kurz warten.'], 429);
                $pid = strtolower(trim((string)($in['uid'] ?? '')));
                if (!nx_uid_ok($pid)) throw new NxError('Ungültige VRChat-User-ID.');
                nx_contact_note($acc['vrc_id'], $pid, 'ask');   // wer fragt, hat die Person auf seiner Freigabeliste
                if (!nx_peer_may_know($acc['vrc_id'], $pid)) $out(['uid' => $pid, 'nsfw' => false, 'known' => false]);
                $p = nx_account($pid);
                $ok = $p && empty($p['banned']) && nx_nsfw_allowed($p);
                if (!$p) { require_once __DIR__ . '/inc/modules/federation.php'; $ok = fed_peer18($pid); }   // 8.2: unbekannt hier → signiert bei Partner-Servern nachfragen
                $out(['uid' => $pid, 'nsfw' => (bool)$ok, 'known' => true]);
            }
            case 'peer_allow': {
                // Freigabeliste der App: diese Personen dürfen meinen 18+/NSFW-Stand über a=peer sehen (on=false → zurücknehmen)
                $ids = array_slice(array_values(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), (array)($in['uids'] ?? [])), 'nx_uid_ok')), 0, 200);
                $on = !array_key_exists('on', $in) || !empty($in['on']);
                foreach ($ids as $pid) {
                    if ($on) nx_contact_note($acc['vrc_id'], $pid, 'allow');
                    else nx_db()->prepare('DELETE FROM nexus_contacts WHERE a = ? AND b = ?')->execute([$acc['vrc_id'], $pid]);
                }
                $out(['ok' => true, 'count' => count($ids)]);
            }
            case 'logout': nx_logout($acc, preg_replace('/[^0-9a-f]/', '', (string)($in['device'] ?? ''))); $out(['ok' => true]);
        }
        $out(['error' => 'Unbekannte Aktion.'], 400);
    } catch (NxLinkError $e) {
        $out(['error' => $e->getMessage()] + $e->extra, $e->status);
    } catch (NxError $e) {
        $out(['error' => $e->getMessage()], $e->getMessage() === 'Nicht angemeldet.' ? 401 : 400);
    } catch (Throwable $e) {
        error_log('nexusacct: ' . $e->getMessage());
        $out(['error' => 'Serverfehler.'], 500);
    }
}

// =============================== Verwaltung (Webseite) ===============================
require_permission('admin.access');
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    guard_post('admin.access');
    $do = (string)($_POST['do'] ?? '');
    $id = strtolower((string)($_POST['vrc_id'] ?? ''));
    try {
        if ($do === 'service') { set_setting('nexus_service_uid', (string)(int)($_POST['uid'] ?? 0)); $msg = 'Dienst-Konto gespeichert.'; }
        elseif ($do === 'ban' && nx_uid_ok($id)) { nx_db()->prepare('UPDATE nexus_accounts SET banned = ?, nsfw_on = 0 WHERE vrc_id = ?')->execute([empty($_POST['off']) ? 1 : 0, $id]); if (empty($_POST['off'])) { require_once __DIR__ . '/inc/modules/bans.php'; ban_end_remote($id); nx_db()->prepare('DELETE FROM nexus_devices WHERE vrc_id = ?')->execute([$id]); } nw_log('web:' . user_label(), empty($_POST['off']) ? 'Admin: Konto gesperrt' : 'Admin: Konto entsperrt', $id); $msg = 'Gespeichert.'; }
        elseif ($do === 'recheck' && nx_uid_ok($id)) { $ok = nx_apply_age($id, nx_vrc_user($id)); $msg = $ok ? 'Verified 18+ (noch gültig)' : 'Keine gültige Freigabe (VRChat meldet keine Verifizierung oder sie wurde noch nicht auf dem Profil bestätigt).'; }
        elseif ($do === 'cron') { $msg = nx_cron(20) . ' Konten neu geprüft.'; }
        audit('Nexus-Konten', $do . ' ' . $id, 'info');
    } catch (NxError $e) { $msg = $e->getMessage(); }
}
$svc = nx_service_uid();
$users = site_db()->query('SELECT id, username FROM users ORDER BY username')->fetchAll(PDO::FETCH_ASSOC);
$vacc = []; foreach ($users as $u) { $x = vrc_account((int)$u['id']); if (vrc_session_ok($x)) $vacc[(int)$u['id']] = $x['display_name'] ?? ''; }
$list = nx_db()->query('SELECT a.*, (SELECT COUNT(*) FROM nexus_devices d WHERE d.vrc_id = a.vrc_id) AS devs FROM nexus_accounts a ORDER BY last_seen DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
$when = fn($t) => $t ? date('d.m.Y H:i', (int)$t) : '–';
$dups = vrc_duplicates();   // Besitzerin 2026-12-11: Altbestand – dieselbe VRChat-ID an mehreren GhostIDs
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nexus-Konten · GhostNode</title>
    <?php echo emoji_favicon('ausweis'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <style>
        a { color: #38d5e6; }
        .nx-wrap { max-width: 1100px; margin: 0 auto; padding: 20px 16px 60px; position: relative; z-index: 2; }
        .nx-sec h2 { color: var(--accent-cyan); font-size: .9rem; letter-spacing: 2px; text-transform: uppercase; border-bottom: 1px solid var(--border-color); padding-bottom: 8px; }
        .nx-card { background: var(--panel-bg); border: 1px solid var(--border-color); clip-path: var(--cut-sm); padding: 14px; margin: 10px 0; }
        .nx-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .nx-msg { padding: 10px 14px; border-left: 3px solid var(--accent-gold); background: rgba(243,194,98,.08); }
        table { width: 100%; border-collapse: collapse; font-size: .82rem; } th, td { padding: 6px 8px; border-bottom: 1px solid rgba(56,213,230,.12); text-align: left; }
        .ok { color: var(--accent-green, #51e57e); } .bad { color: #ff5c5c; } .muted { color: var(--text-muted); }
        @media (max-width: 700px) { table, tbody, tr, td { display: block; } thead { display: none; } td { border: 0; padding: 2px 0; } tr { border-bottom: 1px solid var(--border-color); padding: 8px 0; } }
    </style>
</head>
<body>
<div class="nx-wrap">
    <h1>NEXUS-KONTEN</h1>
    <p class="muted">Zentrales Konto der VRC-Nexus-App (an der VRChat-User-ID; verbunden wird nur über die GhostID-Anmeldung der App – „Mit GhostID verbinden“, eine GhostID je VRChat-Konto). „Verified 18+“ vergibt nur die Person selbst auf ihrem Webseiten-Profil (VRChats eigene Altersverifizierung, gültig <?= (int)(nx_age_valid() / 86400) ?> Tage). Hier kann man nur entziehen (manuell vergeben kann nur die Besitzerin in der Zentrale → Nexus-Konten).</p>
    <?php if ($msg !== ''): ?><p class="nx-msg"><?= e($msg) ?></p><?php endif; ?>
    <section class="nx-sec"><h2>Dienst-Konto für die VRChat-Prüfung</h2>
        <form method="post" class="nx-card nx-row"><input type="hidden" name="do" value="service">
            <select name="uid"><option value="0">– keins –</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"<?= $svc === (int)$u['id'] ? ' selected' : '' ?><?= isset($vacc[(int)$u['id']]) ? '' : ' disabled' ?>><?= e($u['username']) ?><?= isset($vacc[(int)$u['id']]) ? ' → VRChat: ' . e($vacc[(int)$u['id']]) : ' (kein VRChat verbunden)' ?></option><?php endforeach; ?></select>
            <button class="btn">Speichern</button>
            <span class="muted">Empfehlung: ein eigenes VRChat-Zweitkonto im Dashboard (VRC Nexus) verbinden und hier wählen.</span></form>
        <form method="post" class="nx-row"><input type="hidden" name="do" value="cron"><button class="btn">⟳ Ablaufende Freigaben jetzt prüfen</button></form>
    </section>
    <?php if ($dups): ?>
    <section class="nx-sec"><h2>Doppelte VRChat-Verbindungen (<?= count($dups) ?>)</h2>
        <div class="nx-card"><p class="muted">Pro VRChat-Konto ist nur eine GhostID erlaubt. Für diese IDs wird „Mit GhostID verbinden“ abgelehnt, bis nur noch eine Verbindung übrig ist. Lösen (Besitzerin oder RootAdmin, mit Passwort + 2FA): <a href="admin.php?tab=nx_accounts">Admin-Zentrale → Nexus-Konten</a>.</p>
        <table><thead><tr><th>VRChat-ID</th><th>GhostIDs</th></tr></thead><tbody>
        <?php foreach ($dups as $dv => $du): ?><tr><td><code><?= e($dv) ?></code></td><td><?= e(implode(', ', array_map(fn($x) => (string)(user_load($x)['username'] ?? ('#' . $x)) . ' (#' . $x . ')', $du))) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
    <?php endif; ?>
    <section class="nx-sec"><h2>Konten (<?= count($list) ?>)</h2>
        <div class="nx-card"><table><thead><tr><th>Name</th><th>VRChat-ID</th><th>Verified 18+</th><th>NSFW</th><th>Geräte</th><th>Zuletzt</th><th></th></tr></thead><tbody>
        <?php foreach ($list as $a): $v = nx_verified18($a); ?>
            <tr><td><?= e($a['display_name']) ?><?= $a['banned'] ? ' <span class="bad">gesperrt</span>' : '' ?></td><td><code><?= e($a['vrc_id']) ?></code></td>
                <td class="<?= $v ? 'ok' : 'bad' ?>"><?= $v ? 'bis ' . e($when($a['age_until'])) . (nx_manual_active($a) ? ' (manuell, Besitzerin)' : '') : e($a['age_status'] ?: '–') ?></td><td><?= $v && $a['nsfw_on'] ? 'an' : 'aus' ?></td>
                <td><?= (int)$a['devs'] ?></td><td><?= e($when($a['last_seen'])) ?></td>
                <td class="nx-row"><form method="post"><input type="hidden" name="do" value="recheck"><input type="hidden" name="vrc_id" value="<?= e($a['vrc_id']) ?>"><button class="btn">⟳ 18+</button></form>
                    <form method="post"><input type="hidden" name="do" value="ban"><input type="hidden" name="vrc_id" value="<?= e($a['vrc_id']) ?>"><?php if ($a['banned']): ?><input type="hidden" name="off" value="1"><button class="btn">Entsperren</button><?php else: ?><button class="btn" onclick="return confirm('Konto sperren und alle Geräte abmelden?')">Sperren</button><?php endif; ?></form></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </section>
    <p><a href="admin.php">← Admin-Zentrale</a> · <a href="nexuswarn.php"><?= gn_ui('warnung') ?> Nexus-Warnliste</a></p>
</div>
</body>
</html>
