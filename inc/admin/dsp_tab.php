<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale 9.6 – „🚫 Wegwerf-Mails“ (Recht users.manage): eigene Sperr-/Ausnahmeliste, Schalter, Prüfung einer Adresse,
 * Liste der bestehenden Konten mit Wegwerf-Adresse (nur Hinweis – bestehende Konten bleiben unberührt). Logik: inc/modules/disposable.php.
 */
require_once __DIR__ . '/../modules/disposable.php';

const DSP_ADMIN_TABS = ['disposable' => ['🚫', 'Wegwerf-Mails', 'users.manage']];
const DSP_ADMIN_ACTIONS = ['dsp_save' => 'users.manage'];

function admin_dsp_post(string $act, array $in): string {
    if ($act !== 'dsp_save') throw new InvalidArgumentException('Unbekannte Aktion.');
    dsp_save_custom((string)($in['deny'] ?? ''), (string)($in['allow'] ?? ''), !empty($in['on']), !empty($in['mx']));
    audit('Wegwerf-Mail-Sperre gespeichert', 'Sperrliste ' . count(dsp_custom()['deny']) . ' · Ausnahmen ' . count(dsp_custom()['allow']) . ' · ' . (dsp_enabled() ? 'an' : 'aus'));
    return 'Gespeichert.';
}

function admin_dsp_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $c = dsp_custom();
    $probe = trim((string)($_GET['probe'] ?? ''));
    echo '<div class="grid"><div class="panel sz-l"><div class="panel-title"><span>// Wegwerf-E-Mail-Adressen sperren</span></div>'
        . '<p class="muted small">Gilt bei der Registrierung und beim Ändern der E-Mail-Adresse. Bestehende Konten bleiben unberührt. Mitgelieferte Liste: '
        . number_format(count(dsp_builtin()), 0, ',', '.') . ' Domains (CC0, siehe docs/third-party.md).</p>'
        . '<form method="POST" action="admin.php?tab=disposable"><input type="hidden" name="tab" value="disposable"><input type="hidden" name="action" value="dsp_save">'
        . '<label><input type="checkbox" name="on" value="1"' . (dsp_enabled() ? ' checked' : '') . '> Sperre aktiv</label><br>'
        . '<label><input type="checkbox" name="mx" value="1"' . (dsp_mx_enabled() ? ' checked' : '') . '> Auch den Mail-Server (MX) der Domain prüfen</label>'
        . '<label class="field" for="dsp-deny">Zusätzlich sperren (eine Domain pro Zeile)</label><textarea id="dsp-deny" name="deny" rows="6" maxlength="60000" placeholder="beispiel-wegwerf.de">' . $h(implode("\n", array_keys($c['deny']))) . '</textarea>'
        . '<label class="field" for="dsp-allow">Ausnahmen – immer erlaubt (eine Domain pro Zeile)</label><textarea id="dsp-allow" name="allow" rows="4" maxlength="60000" placeholder="meine-firma.de">' . $h(implode("\n", array_keys($c['allow']))) . '</textarea>'
        . '<p><button class="btn btn-primary">Speichern</button></p></form></div>';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Adresse prüfen</span></div>'
        . '<form method="GET" action="admin.php"><input type="hidden" name="tab" value="disposable"><label class="field" for="dsp-probe">E-Mail-Adresse oder Domain</label>'
        . '<input type="text" id="dsp-probe" name="probe" maxlength="190" value="' . $h($probe) . '"> <button class="btn">Prüfen</button></form>';
    if ($probe !== '') {
        $dom = strpos($probe, '@') !== false ? dsp_email_domain($probe) : dsp_norm_domain($probe);
        $why = $dom === '' ? 'ungültig' : dsp_domain_reason($dom);
        echo '<p>' . ($dom === '' ? '⚠ Keine gültige Domain.' : ($why === '' ? '✅ Erlaubt.' : '🚫 Gesperrt (' . $h($why) . ').')) . '</p>';
    }
    echo '</div>';
    $rows = [];
    foreach (site_db()->query("SELECT id, username, display_name, email FROM users WHERE email <> '' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $u)
        if (dsp_email_listed((string)$u['email'])) $rows[] = $u;
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Bestehende Konten mit Wegwerf-Adresse (' . count($rows) . ')</span></div>';
    if (!$rows) echo '<p class="muted">Keine.</p>';
    else {
        echo '<p class="muted small">Nur ein Hinweis – diese Konten werden nicht gesperrt oder geändert.</p><ul>';
        foreach (array_slice($rows, 0, 200) as $u) echo '<li><a href="admin.php?tab=users&amp;user=' . (int)$u['id'] . '">' . $h($u['display_name'] ?: $u['username']) . '</a> <small class="muted">@' . $h($u['username']) . ' · ' . $h(dsp_email_domain($u['email'])) . '</small></li>';
        echo '</ul>';
    }
    echo '</div></div>';
}
