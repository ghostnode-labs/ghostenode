<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „📺 GhostLive“ (inc/modules/ghostlive.php): Stand der Sendung, Not-Stopp, Aufheben. Sichtbar mit live.moderate
 * (Besitzerin/RootAdmin immer), Ändern nur mit Zwei-Faktor-Anmeldung und nie in „Ansicht als Rolle“, protokolliert. Kein Schlüssel.
 */
require_once __DIR__ . '/../modules/ghostlive.php';

const GLIVE_ADMIN_TABS = ['ghostlive' => ['📺', 'GhostLive', 'live.moderate']];
const GLIVE_ADMIN_ACTIONS = ['glive_stop' => 'live.moderate', 'glive_release' => 'live.moderate'];

function admin_glive_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    try {
        if (!glive_may_moderate($me)) throw new GliveError('Dafür fehlt deiner Rolle das Recht „GhostLive moderieren“.');
        if (!twofa_session_2fa($me)) throw new GliveError('Das geht nur mit einer Anmeldung mit Zwei-Faktor.');
        if ($act === 'glive_stop') {
            glive_stop($me);
            return glive_running() ? 'Not-Stopp ausgelöst: neue Fenster gesperrt. Die Sendung wird beendet … (höchstens eine Minute, dann diese Seite neu laden).'
                : 'Not-Stopp ausgelöst: neue Fenster gesperrt, es läuft keine Sendung.';
        }
        if ($act === 'glive_release') { glive_release($me); return 'Not-Stopp aufgehoben.'; }
        throw new GliveError('Unbekannte Aktion.');
    } catch (GliveError $e) { throw new InvalidArgumentException($e->getMessage()); }
}

function admin_glive_view(?array $me = null): void {
    if (!can('live.moderate')) return;
    $me = $me ?? current_user();
    $may = glive_may_moderate($me);
    $btn = fn(string $action, string $label, string $class) => '<form method="POST" action="admin.php?tab=ghostlive" style="margin:0"><input type="hidden" name="tab" value="ghostlive">'
        . '<input type="hidden" name="action" value="' . $action . '"><button class="btn ' . $class . '" style="min-height:36px">' . $label . '</button></form>';
    echo '<div class="gna-grid">';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Sendung</span></div>';
    if (!glive_installed()) echo '<p>Der Dienst ist auf diesem Server noch nicht eingerichtet (<code data-no-i18n>ghostnode ghostlive install</code>).</p>';
    else {
        $s = glive_state(); $p = glive_phase($s);
        $srv = glive_server_window();   // was der Server wirklich offen hat – auch Fenster aus dem Terminal
        $time = fn(int $t) => '<span data-no-i18n>' . e((new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(GLIVE_TZ))->format('d.m. H:i')) . '</span>';
        $running = glive_running();
        if ($running && (glive_web_stop() || ($p === 'zu' && glive_mark('web-id') !== ''))) echo '<p><b>Die Sendung wird beendet …</b></p>';
        elseif ($p !== 'zu') echo '<p>' . ($p === 'offen' ? (glive_online() ? 'Live: ' : 'Fenster offen, noch kein Bild: ') : 'Wird gerade geöffnet: ') . '<b data-no-i18n>' . e($s['name']) . '</b> (Konto #' . $s['uid'] . '), '
            . ($s['ub'] ? 'ohne Zeitbegrenzung' : 'bis ' . $time($s['bis'])) . ($s['titel'] !== '' ? '<br><span data-no-i18n>' . e($s['titel']) . '</span>' : '') . '</p>';
        elseif ($srv > 0) echo '<p><b>Sendefenster aus dem Terminal</b> offen ' . ($srv === GLIVE_UNLIMITED ? 'ohne Zeitbegrenzung' : 'bis ' . $time($srv)) . (glive_online() ? ' – es wird gesendet.' : ' – noch kein Bild.') . '</p>';
        elseif ($running) echo '<p><b>Es wird noch gesendet</b> – der Server trennt Sendungen ohne Fenster.</p>';
        else echo '<p>Kein Sendefenster offen.</p>';
        if (glive_server_off()) echo '<p><b>Auf dem Server per Not-Stopp aus</b> (wieder an: <code data-no-i18n>ghostnode ghostlive start</code>).</p>';
        echo '<p><a href="live.php">Zur Seite GhostLive</a></p>';
    }
    echo '</div>';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Not-Stopp</span></div>';
    if (glive_web_stop()) {
        echo '<p><b>Not-Stopp aktiv:</b> niemand kann ein Sendefenster öffnen.</p>';
        echo '<p>' . (glive_running() ? 'Die laufende Sendung wird beendet …' : 'Die Sendung ist beendet.') . '</p>';
        echo glive_is_top($me) ? $btn('glive_release', 'Not-Stopp aufheben', '') : '<p>Aufheben können nur Besitzerin und RootAdmin.</p>';
    } else {
        echo '<p>Beendet die laufende Sendung (Schlüssel weg, Verbindung getrennt, Server schließt in höchstens einer Minute) und sperrt neue Fenster.</p>';
        echo $may ? $btn('glive_stop', 'Not-Stopp', 'btn-danger') : '<p>In „Ansicht als Rolle“ wird nur angesehen.</p>';
    }
    echo '<p>Endgültig auf dem Server: <code data-no-i18n>ghostnode ghostlive stop</code></p></div></div>';
}
