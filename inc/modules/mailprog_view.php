<?php
/**
 * 📬 Postfach → 📱 Mail-Programm (eingebunden von postfach.php, Variablen der Seite: $uid, $me, $appPw) – Server-Angaben für Thunderbird,
 * Outlook und Handy, App-Passwörter (erstellen, einmal anzeigen, widerrufen) und der Link zum Webmailer (nur mit Recht mail.webmail).
 * Alle Formulare gehen per POST an postfach.php (guard_post, nur eigene Daten). Raster: zwei Karten je M. Logik: inc/modules/mailprog.php.
 */
if (!isset($uid, $me) || !function_exists('mp_client_config')) { http_response_code(404); exit; }
$mpc = mp_client_config($me);
$mpList = mp_pw_list($uid);
$mpDate = fn($t) => $t ? date('d.m.Y H:i', (int)$t) : '';
$mpSvc = ['imap' => 'IMAP', 'pop3' => 'POP3', 'smtp' => 'SMTP', 'sieve' => 'Filter'];
?>
<section class="pf-card sz-m" aria-labelledby="pf-mp-h"><h2 id="pf-mp-h">📱 Mail-Programm einrichten</h2>
    <p class="pf-muted">Lies und schreibe deine Mails auch in Thunderbird, Outlook oder der Mail-App auf dem Handy. Viele Programme finden die Angaben von selbst, wenn du deine Adresse eingibst.</p>
    <dl class="pf-mp-dl">
        <dt>Benutzername</dt><dd><code data-no-i18n><?php echo e($mpc['address']); ?></code> <button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($mpc['address']); ?>" aria-label="Adresse kopieren">⧉</button></dd>
        <dt>Passwort</dt><dd>ein App-Passwort von dieser Seite – nie dein Passwort der Webseite</dd>
        <dt>Server</dt><dd><code data-no-i18n><?php echo e($mpc['host']); ?></code> <button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($mpc['host']); ?>" aria-label="Servernamen kopieren">⧉</button></dd>
        <dt>Posteingang (IMAP)</dt><dd><span data-no-i18n>Port <?php echo (int)$mpc['ports']['imap']; ?> · SSL/TLS</span></dd>
        <dt>Posteingang (POP3)</dt><dd><span data-no-i18n>Port <?php echo (int)$mpc['ports']['pop3']; ?> · SSL/TLS</span></dd>
        <dt>Postausgang (SMTP)</dt><dd><span data-no-i18n>Port <?php echo (int)$mpc['ports']['smtp_tls']; ?> · SSL/TLS</span> <span class="pf-muted">oder</span> <span data-no-i18n>Port <?php echo (int)$mpc['ports']['smtp_starttls']; ?> · STARTTLS</span></dd>
    </dl>
    <?php if (!$mpc['can_send']): ?><p class="pf-muted pf-deny">Senden über ein Mail-Programm geht erst, wenn du auch im Postfach schreiben darfst (Recht „mail.send“). Lesen geht sofort.</p><?php endif; ?>
    <div class="pf-acts">
        <?php if ($mpc['webmail'] !== ''): ?><a class="btn btn-sm" href="<?php echo e($mpc['webmail']); ?>" target="_blank" rel="noopener">🌐 Webmail öffnen</a><?php endif; ?>
        <a class="btn btn-sm" href="mailconfig.php?t=apple">🍎 Profil für iPhone, iPad und Mac</a>
    </div>
    <p class="pf-muted" style="margin:10px 0 0">Das Apple-Profil enthält nur Server und Adresse, kein Passwort. Das App-Passwort gibst du danach am Gerät ein.</p>
</section>
<section class="pf-card sz-m" aria-labelledby="pf-mpw-h"><h2 id="pf-mpw-h">🔑 App-Passwörter</h2>
    <?php if (is_string($appPw ?? null) && $appPw !== ''): ?>
    <div class="pf-mp-pw" role="status">
        <p style="margin:0 0 8px"><b>Dein neues App-Passwort</b></p>
        <p style="margin:0 0 8px"><code data-no-i18n id="pf-mp-new"><?php echo e($appPw); ?></code> <button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($appPw); ?>" aria-label="App-Passwort kopieren">⧉</button></p>
        <p class="pf-muted" style="margin:0">Jetzt ins Mail-Programm eintragen (mit oder ohne Bindestriche). Es wird nicht noch einmal angezeigt.</p>
    </div>
    <?php endif; ?>
    <p class="pf-muted">Jedes Gerät bekommt ein eigenes Passwort. Geht ein Gerät verloren, widerrufst du nur dieses eine.</p>
    <?php if ($mpList): ?>
    <ul class="pf-mp-list">
    <?php foreach ($mpList as $r): ?>
        <li><span><b data-no-i18n><?php echo e((string)$r['name']); ?></b> <span class="pf-muted" data-no-i18n><?php echo e((string)$r['selector']); ?>…</span><br>
            <span class="pf-muted"><span>erstellt</span> <span data-no-i18n><?php echo e($mpDate($r['created'])); ?></span> · <?php if ($r['last_used']): ?><span>zuletzt benutzt</span> <span data-no-i18n><?php echo e($mpDate($r['last_used']) . ' (' . ($mpSvc[(string)$r['last_service']] ?? '?') . ((string)$r['last_ip'] !== '' ? ', ' . $r['last_ip'] : '') . ')'); ?></span><?php else: ?><span>noch nie benutzt</span><?php endif; ?></span></span>
            <form method="POST" action="postfach.php"><input type="hidden" name="action" value="apppw_revoke"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><button class="btn btn-sm btn-danger" aria-label="App-Passwort widerrufen: <?php echo e((string)$r['name']); ?>">🗑 Widerrufen</button></form></li>
    <?php endforeach; ?>
    </ul>
    <?php else: ?><p class="pf-muted">Noch kein App-Passwort.</p><?php endif; ?>
    <?php if (count($mpList) < MP_MAX_APP_PW): ?>
    <form method="POST" action="postfach.php" class="pf-form"><input type="hidden" name="action" value="apppw_create">
        <label>Name (z. B. „Handy“ oder „Thunderbird“)<input name="name" maxlength="40" autocomplete="off"></label>
        <div class="pf-acts" style="margin:0"><button class="btn btn-gold">🔑 App-Passwort erstellen</button></div>
    </form>
    <?php else: ?><p class="pf-muted">Höchstens <?php echo MP_MAX_APP_PW; ?> App-Passwörter – bitte erst eines widerrufen.</p><?php endif; ?>
</section>
