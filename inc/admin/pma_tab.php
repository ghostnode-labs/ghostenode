<?php
/**
 * Admin-Zentrale – Bereich „🗄 Datenbank (phpMyAdmin)“ (Recht database.admin, Administratoren haben es immer, sonst niemand von selbst).
 * Zeigt den Stand der Installation (vom Root-Script „ghostnode pma“) und öffnet phpMyAdmin über pma.php (signon) in einem neuen Tab.
 * Ohne MariaDB/MySQL oder ohne Installation: Erklärung mit dem Befehl. Zugangsdaten erscheinen hier nie.
 */
require_once __DIR__ . '/../modules/pma.php';

const PMA_ADMIN_TABS = ['pma' => ['🗄', 'Datenbank (phpMyAdmin)', PMA_PERMISSION]];

function pma_kv(string $k, string $v): string {
    return '<div class="kv"><span class="muted">' . e($k) . '</span><b class="mono">' . e($v !== '' ? $v : '–') . '</b></div>';
}

function admin_pma_view(): void {
    $st = pma_status();
    $me = current_user();
    $why = pma_denied_reason($me);
    echo '<style>.pma-grid .pma-open{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:14px 0 6px}.pma-grid .pma-open form{margin:0}'
        . '.pma-grid .btn-lg{min-height:44px;padding:10px 22px;font-size:.95rem}.pma-grid .pma-cmd{display:block;font-family:var(--font-mono,monospace);font-size:.82rem;padding:8px 10px;margin:8px 0;'
        . 'background:rgba(0,0,0,.25);border:1px solid rgba(56,213,230,.18);overflow-wrap:anywhere}.pma-grid p{line-height:1.55}.pma-grid ul{margin:6px 0 0 18px;line-height:1.6;font-size:.85rem}'
        . '.pma-grid .kv b{overflow-wrap:anywhere;text-align:right}</style>';
    echo '<div class="grid2 pma-grid">';
    if ($st['state'] !== 'ready') {
        $sqlite = $st['state'] === 'sqlite';
        echo '<div class="panel sz-l"><div class="panel-title"><span>// phpMyAdmin ' . ($sqlite ? 'gibt es nur mit MariaDB/MySQL' : 'ist nicht eingerichtet') . '</span></div>';
        if ($sqlite) {
            echo '<p>Die Webseite speichert ihre Daten gerade in <b>SQLite</b>-Dateien. phpMyAdmin arbeitet nur mit einer <b>MariaDB/MySQL</b>-Datenbank.'
                . ' Auf dem GhostNode-Root-Server zuerst auf MariaDB umziehen (Bereich <a href="admin.php?tab=database">Datenbank</a> oder per SSH), dann phpMyAdmin einrichten:</p>'
                . '<code class="pma-cmd">ghostnode usedb</code><code class="pma-cmd">ghostnode pma update</code>';
        } else {
            echo '<p>Die Webseite nutzt MariaDB/MySQL, aber phpMyAdmin ist auf diesem Server (noch) nicht installiert. Als root auf dem Server ausführen:</p>'
                . '<code class="pma-cmd">ghostnode pma update</code>'
                . '<p class="muted small">Das Script lädt eine fest eingestellte, geprüfte phpMyAdmin-Version (Prüfsumme + Signatur), legt einen eigenen Datenbank-Benutzer nur für die Datenbank der Webseite an'
                . ' und richtet einen geheimen Pfad ein. Danach erscheint hier der Knopf „Öffnen“. Läuft auch bei jedem <code>ghostnode update</code> mit. Auf Webhosting ohne Root-Zugang (z. B. Plesk) bitte das phpMyAdmin des Anbieters benutzen.</p>';
        }
        echo '</div><div class="panel sz-s"><div class="panel-title"><span>// Befehle</span></div><ul>'
            . '<li><code>ghostnode pma status</code> – Stand</li><li><code>ghostnode pma update</code> – einrichten/aktualisieren</li>'
            . '<li><code>ghostnode pma rollback</code> – vorherige Version</li><li><code>ghostnode pma remove</code> – entfernen</li></ul></div></div>';
        return;
    }
    $token = pma_csrf_token();
    $form = function (bool $newTab, string $label, string $cls) use ($token): string {
        return '<form method="POST" action="pma.php"' . ($newTab ? ' target="_blank" rel="noopener"' : '') . '>'
            . '<input type="hidden" name="action" value="open"><input type="hidden" name="pma_token" value="' . e($token) . '">'
            . '<button type="submit" class="' . $cls . '">' . e($label) . '</button></form>';
    };
    echo '<div class="panel sz-m"><div class="panel-title"><span>// 🗄 phpMyAdmin</span><span class="muted small">Anmeldung über dein Konto</span></div>'
        . pma_kv('Installierte Version', $st['installed']) . pma_kv('Festgelegte Version (Script)', $st['pinned'])
        . pma_kv('Letztes Update', $st['updated'] !== '' ? date('d.m.Y H:i', (int)strtotime($st['updated'])) : '')
        . pma_kv('Datenbank-Benutzer', $st['user']) . pma_kv('Datenbank', $st['db'])
        . ($st['prev'] !== '' ? pma_kv('Vorherige Version (Rollback)', $st['prev']) : '');
    if ($st['installed'] !== '' && $st['pinned'] !== '' && $st['installed'] !== $st['pinned']) echo '<div class="flash warn" style="margin:10px 0 0">Installiert ist nicht die festgelegte Version – auf dem Server <code>ghostnode pma update</code> ausführen.</div>';
    if ($why !== null) {
        $tfa = str_contains($why, 'Zwei-Faktor');
        echo '<div class="flash warn" style="margin:12px 0 0">🔐 ' . e($why) . ($tfa ? ' <a href="admin.php?tab=account#tfa">Zwei-Faktor einrichten (Mein Konto)</a>' : '') . '</div>'
            . '<div class="pma-open"><button type="button" class="btn btn-gold btn-lg" disabled aria-disabled="true" title="' . e($why) . '">🗄 Öffnen</button></div>';
    } elseif (($fw = twofa_floor_reason($me, 'pma')) !== '') {   // 🧱 fester Boden: erst frisch mit Passwort + 2FA bestätigen (5 Minuten)
        echo '<div class="flash warn" style="margin:12px 0 0">🔐 ' . e($fw) . '</div>'
            . '<form method="POST" class="pma-open" autocomplete="off"><input type="hidden" name="tab" value="pma"><input type="hidden" name="action" value="tf_stepup"><input type="hidden" name="tf_scope" value="pma">'
            . sv_stepup_fields($me, 'pma') . ' <button class="btn btn-sm">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>';
    } else {
        echo '<div class="pma-open">' . $form(true, '🗄 Öffnen', 'btn btn-gold btn-lg') . $form(false, 'Im selben Fenster öffnen', 'btn btn-sm') . '</div>'
            . '<p class="muted small">Öffnet in einem neuen Tab (in der VRC-Nexus-App: „Im selben Fenster öffnen“). Jede Anmeldung wird im <a href="admin.php?tab=audit">Protokoll</a> vermerkt.'
            . ' Abmelden in phpMyAdmin oder hier auf der Webseite beendet den Zugang; nach 24 Minuten ohne Nutzung bzw. spätestens nach 8 Stunden ist eine neue Anmeldung nötig.</p>';
    }
    echo '</div>';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ⚠ Direkter Datenbank-Zugriff</span></div>'
        . '<p>phpMyAdmin arbeitet <b>direkt</b> auf der Datenbank der Webseite – ohne die Prüfungen der Webseite. Gelöschte oder geänderte Zeilen (Benutzer, Rollen, Rechte, Einstellungen) lassen sich nicht rückgängig machen;'
        . ' falsche Werte können die Seite oder die Anmeldung lahmlegen. Altersprüfung (18+), Besitzer-Sperre und Rechte nie direkt in der Datenbank umgehen.</p>'
        . '<p><b>Vorher Backup:</b></p><div class="pma-open">';
    if (can('system.manage') && function_exists('sv_status') && sv_status()) {
        echo '<form method="POST"><input type="hidden" name="tab" value="pma"><input type="hidden" name="action" value="sv_do"><input type="hidden" name="do" value="backup">'
            . '<button class="btn btn-sm">💾 Server-Backup jetzt (ghostnode backup)</button></form>';
    }
    if (can('backup.download')) echo '<a class="btn btn-sm" href="backup.php">⇩ Backup herunterladen</a>';
    if (can('system.manage')) echo '<a class="btn btn-sm" href="admin.php?tab=server">🖥 Backups ansehen</a>';
    echo '</div><p class="muted small">Ohne diese Rechte: per SSH <code>ghostnode backup</code>. Tägliche Server-Backups liegen in <code>/var/backups/ghostnode</code> (14 Tage).</p></div>';
    echo '</div>';
}
