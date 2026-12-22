<?php
/**
 * Admin-Zentrale – Bereich „🧩 Marktplatz“ (9.3, Recht market.manage): eine Prüf-Warteschlange für Plugins, Themes,
 * Automationen, OSC-Szenen und Assets, die Meldungen aus dem Marktplatz/der Asset-Sammlung und die Einstellungen.
 * Logik: inc/modules/market2.php (Pakete, Bewertungen, Meldungen, Assets), market.php / themes_market.php (Plugins, Themes).
 */
require_once __DIR__ . '/../modules/market2.php';
require_once __DIR__ . '/../modules/marktverkauf.php';

const MKT_ADMIN_TABS = ['market' => ['🧩', 'Marktplatz', 'market.manage']];
const MKT_ADMIN_ACTIONS = ['mkt_settings', 'mkt_review', 'mkt_report', 'mkt_delete', 'mkt_key_reset', 'mkt_sellbadge'];

function admin_market_post(string $act, array $in): string {
    mkt_schema();
    $me = current_user();
    $note = (string)($in['note'] ?? '');
    switch ($act) {
        case 'mkt_settings':
            mkt_cfg_save($in);
            audit('Marktplatz: Einstellungen gespeichert');
            return 'Einstellungen gespeichert.';
        case 'mkt_review':
            $d = (string)($in['decision'] ?? '');
            $t = (string)($in['type'] ?? '');
            if ($t === 'plugin') mk_review((string)($in['ref'] ?? ''), (string)($in['version'] ?? ''), $d, $note);
            elseif ($t === 'theme') tm_review((string)($in['ref'] ?? ''), $d, $note);
            elseif (isset(MKT_PKG_KINDS[$t])) mkt_pkg_review((int)($in['id'] ?? 0), $d, $note, $me);
            elseif ($t === 'asset') mkt_asset_review((int)($in['id'] ?? 0), $d, $note, $me);
            else throw new InvalidArgumentException('Unbekannter Typ.');
            return (MKT_STATUS[$d] ?? $d) . ' – gespeichert.';
        case 'mkt_report':
            mkt_report_handle((int)($in['id'] ?? 0), (string)($in['do'] ?? ''), $note, $me);
            return 'Meldung bearbeitet.';
        case 'mkt_sellbadge':
            $list = array_slice(array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(preg_replace('/[^\p{L}\p{N} _.:-]/u', '', trim($x)), 0, 80), explode(',', (string)($in['badges'] ?? ''))), fn($x) => $x !== ''))), 0, 10);
            set_setting('mkt_seller_badges', implode(', ', $list));
            audit('Marktplatz: Verkäufer-Abzeichen eingestellt', $list ? implode(', ', $list) : 'Standard (Namens-Muster)');
            return 'Gespeichert.';
        case 'mkt_key_reset':
            return mkt_scene_key_reset((int)($in['user'] ?? 0), $me) ? 'Szenen-Schlüssel zurückgesetzt – der nächste signierte Upload legt ihn neu fest.' : 'Für dieses Konto war kein Schlüssel gespeichert.';
        case 'mkt_delete':
            $t = (string)($in['type'] ?? '');
            if (isset(MKT_PKG_KINDS[$t])) mkt_pkg_delete((int)($in['id'] ?? 0), $me);
            elseif ($t === 'asset') mkt_asset_delete((int)($in['id'] ?? 0), $me);
            else throw new InvalidArgumentException('Unbekannter Typ.');
            return 'Gelöscht.';
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function mkt_admin_form(string $act, array $hidden, string $inner, string $attrs = ''): string {
    $h = '<form method="POST" class="mka-form"' . $attrs . '><input type="hidden" name="tab" value="market"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h . $inner . '</form>';
}
/** Freigeben / Ablehnen (mit Grund) für einen Eintrag */
function mkt_admin_decide(array $hidden, bool $withApprove = true): string {
    $f = '';
    if ($withApprove) $f .= mkt_admin_form('mkt_review', $hidden + ['decision' => 'approved'], '<button class="btn btn-sm btn-gold">Freigeben</button>');
    $f .= mkt_admin_form('mkt_review', $hidden + ['decision' => 'rejected'], '<input name="note" maxlength="300" placeholder="Grund (sieht der Autor)" aria-label="Grund der Ablehnung"><button class="btn btn-sm btn-danger">' . gn_ui('stopp') . ' Ablehnen</button>');
    return '<div class="mka-acts">' . $f . '</div>';
}
/** Link auf den öffentlichen Eintrag */
function mkt_admin_link(string $kind, string $ref): string {
    if ($kind === 'asset') return 'assets.php#asset-' . (int)$ref;
    if ($kind === 'plugin') return 'market.php?type=plugins#' . rawurlencode($ref);
    return 'market.php?type=' . rawurlencode($kind) . '&q=' . rawurlencode($ref);
}

function admin_market_view(): void {
    mkt_schema();
    $cfg = mkt_cfg();
    $plugins = mk_pending();
    $themes = array_values(array_filter(tm_load(), fn($t) => ($t['status'] ?? '') === 'pending'));
    $me = current_user();
    $pkgs = array_values(array_filter(array_merge(mkt_pkgs('pending'), mkt_pkgs('hidden')), fn($p) => !mkl_hidden_from($p, $me)));   // 🔞-Layouts nur für Prüfer mit Verified 18+
    $assets = array_merge(mkt_assets(['status' => 'pending']), mkt_assets(['status' => 'hidden']));
    $reports = array_values(array_filter(mkt_reports('open'), function ($r) use ($me) { $p = $r['kind'] === MKL_KIND ? mkt_pkg(MKL_KIND, (string)$r['ref']) : null; return !$p || !mkl_hidden_from($p, $me); }));
    $total = count($plugins) + count($themes) + count($pkgs) + count($assets);
    $user = fn(int $id) => ($a = mkt_author($id)) && $a['name'] !== '' ? e($a['name']) : '#' . $id;
    ?>
    <style>
    .mka-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; margin-bottom: 16px; }
    .mka-acts { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
    .mka-form { display: inline-flex; gap: 6px; flex-wrap: wrap; align-items: center; margin: 0; }
    .mka-form input[name=note] { width: auto; min-width: 180px; padding: 6px 10px; font-size: .8rem; }
    .mka-tbl { width: 100%; border-collapse: collapse; font-size: .84rem; }
    .mka-tbl td, .mka-tbl th { border-bottom: 1px solid var(--border-color); padding: 8px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
    .mka-tbl th { color: var(--text-muted); font-size: .75rem; text-transform: uppercase; letter-spacing: 1px; }
    .mka-prev { margin: 6px 0 0; padding-left: 18px; max-height: 180px; overflow: auto; color: #c3ccd8; font-size: .8rem; line-height: 1.45; }
    .mka-chip { display: inline-block; font-size: .75rem; padding: 1px 8px; border: 1px solid var(--border-color); border-radius: 999px; color: #c3ccd8; margin: 0 4px 4px 0; }
    .mka-chip.warn { border-color: var(--accent-gold); color: var(--accent-gold); }
    .mka-sha { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .75rem; color: var(--text-muted); }
    .mka-set { display: grid; gap: 10px; }
    .mk-tl { display: grid; gap: 4px; padding: 6px 8px; border: 1px solid var(--border-color); border-radius: 6px; font-size: .75rem; margin-bottom: 6px; }
    .mk-tl-row { display: grid; grid-template-columns: minmax(0, 40%) 1fr; gap: 8px; align-items: center; }
    .mk-tl-n, .mk-tl-more, .mk-tl-axis { color: var(--text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .mk-tl-v { color: var(--accent-cyan); }
    .mk-tl-bar { position: relative; height: 10px; border-radius: 5px; background: rgba(255, 255, 255, .06); }
    .mk-tl-bar i { position: absolute; top: 1px; width: 4px; height: 8px; margin-left: -2px; border-radius: 2px; background: var(--accent-cyan); }
    .mk-tl-axis { display: flex; justify-content: space-between; margin-left: calc(40% + 8px); }
    .mka-set label { display: flex; gap: 8px; align-items: center; font-size: .86rem; }
    .mka-set input[type=number] { width: 100px; }
    @media (max-width: 760px) { .mka-tbl thead { display: none; } .mka-tbl tr, .mka-tbl td { display: block; } .mka-tbl tr { border-bottom: 1px solid var(--border-color); padding: 6px 0; } .mka-tbl td { border: 0; padding: 3px 0; } }
    </style>
    <div class="kpis mka-kpis">
        <div class="kpi"><span class="k">Warten auf Prüfung</span><span class="v"<?= $total ? ' style="color:var(--accent-gold)"' : '' ?>><?= (int)$total ?></span></div>
        <div class="kpi"><span class="k">Offene Meldungen</span><span class="v"<?= $reports ? ' style="color:var(--accent-gold)"' : '' ?>><?= count($reports) ?></span></div>
        <div class="kpi"><span class="k">Pakete (frei)</span><span class="v"><?= count(array_filter(mkt_pkgs('approved'), fn($p) => !mkl_hidden_from($p, $me))) ?></span></div>
        <div class="kpi"><span class="k">Assets (frei)</span><span class="v"><?= count(mkt_assets()) ?></span></div>
    </div>
    <div class="grid">
        <div class="panel sz-xl">
            <div class="panel-title"><span>// Meldungen (<?= count($reports) ?>)</span><a class="btn btn-sm" href="market.php">Marktplatz öffnen</a></div>
            <?php if (!$reports): ?><p class="muted">Keine offenen Meldungen.</p><?php else: ?>
            <table class="mka-tbl"><thead><tr><th>Eintrag</th><th>Grund</th><th>Von</th><th>Aktion</th></tr></thead><tbody>
            <?php foreach ($reports as $r): ?>
                <tr><td><span class="mka-chip"><?= e(MKT_TYPES[$r['kind']][2] ?? 'Asset') ?></span><a href="<?= e(mkt_admin_link((string)$r['kind'], (string)$r['ref'])) ?>" target="_blank" rel="noopener"><?= e((string)$r['ref']) ?></a></td>
                    <td><b><?= e(MKT_REPORT_REASONS[$r['reason']] ?? $r['reason']) ?></b><?= $r['detail'] !== '' ? '<br><span class="muted">' . nl2br(e((string)$r['detail'])) . '</span>' : '' ?></td>
                    <td><?= e((string)($r['username'] ?? '#' . $r['user_id'])) ?><br><small class="muted"><?= date('d.m.Y H:i', (int)$r['created']) ?></small></td>
                    <td><div class="mka-acts">
                        <?= mkt_admin_form('mkt_report', ['id' => $r['id'], 'do' => 'block'], '<input name="note" maxlength="300" placeholder="Grund (sieht der Autor)" aria-label="Grund der Sperre"><button class="btn btn-sm btn-danger">' . gn_ui('stopp') . ' Eintrag sperren</button>') ?>
                        <?= mkt_admin_form('mkt_report', ['id' => $r['id'], 'do' => 'done'], '<button class="btn btn-sm">Erledigt</button>') ?>
                        <?= mkt_admin_form('mkt_report', ['id' => $r['id'], 'do' => 'dismiss'], '<button class="btn btn-sm">✕ Unbegründet</button>') ?>
                    </div></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
        </div>

        <div class="panel sz-xl">
            <div class="panel-title"><span>// Automationen &amp; OSC-Szenen (<?= count($pkgs) ?>)</span></div>
            <?php if (!$pkgs): ?><p class="muted">Nichts zu prüfen.</p><?php else: ?>
            <table class="mka-tbl"><thead><tr><th>Paket</th><th>Was es tut</th><th>Aktion</th></tr></thead><tbody>
            <?php foreach ($pkgs as $p): $d = mkt_pkg_data($p); ?>
                <tr><td><span class="mka-chip<?= $p['status'] === 'hidden' ? ' warn' : '' ?>"><?= e(MKT_TYPES[$p['kind']][0] . ' ' . MKT_TYPES[$p['kind']][2]) ?></span><?= $p['status'] === 'hidden' ? '<span class="mka-chip warn">' . e(MKT_STATUS['hidden']) . '</span>' : '' ?><br>
                    <b><?= e($p['name']) ?></b> <small class="muted"><?= e($p['slug']) ?> · Rev. <?= (int)$p['rev'] ?></small><br><small class="muted">von <?= $user($p['owner']) ?><?= $p['author'] !== '' ? ' („' . e($p['author']) . '“)' : '' ?> · <?= date('d.m.Y H:i', $p['updated']) ?></small>
                    <?= $p['description'] !== '' ? '<p class="muted small">' . nl2br(e($p['description'])) . '</p>' : '' ?>
                    <div class="mka-sha">SHA-256 <?= e(substr($p['sha256'], 0, 24)) ?>… · <?= max(1, (int)round($p['size'] / 1024)) ?> KB</div></td>
                    <td><?= $p['kind'] === 'scene' ? mkt_scene_timeline_html($d) : '' ?><ul class="mka-prev"><?php foreach (mkt_describe($p['kind'], $d, 25) as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul>
                        <a class="btn btn-sm" href="market.php?api=pkg&amp;kind=<?= e($p['kind']) ?>&amp;id=<?= e(rawurlencode($p['slug'])) ?>&amp;dl=1"><?= $p['kind'] === 'scene' ? '.nxscene' : 'JSON' ?></a></td>
                    <td><?= mkt_admin_decide(['type' => $p['kind'], 'id' => $p['id']]) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
        </div>

        <div class="panel sz-xl">
            <div class="panel-title"><span>// <?php echo gn_img('korb', 22); ?> Verkaufsrecht (Im Marktplatz verkaufen)</span></div>
            <p class="muted small">Das VRChat-Abzeichen „Verkäufer in der Creator-Economy“ auf dem verbundenen, geprüften VRChat-Konto gibt automatisch NUR dieses Recht (Rolle „Verkäufer“, nie VIP). Verschwindet es oder wird das Konto getrennt, fällt es weg und die Verkaufs-Angebote werden ausgeblendet (nicht gelöscht). Hinweis: Sobald die echte badgeId bekannt ist, hier eintragen. Die automatische Vergabe ruht, wenn die Prüfung älter als 30 Tage ist (der nächste VRChat-Abgleich bringt sie zurück). Manuell vergibst du es, indem du einer normalen Rolle das Recht „Im Marktplatz verkaufen“ gibst – das bleibt unabhängig vom Abzeichen.</p>
            <?= mkt_admin_form('mkt_sellbadge', [], '<label>Abzeichen-Kennung(en) (badgeId, Abzeichen-Name oder VRChat-Tag system_*/admin_*, Komma-getrennt; leer = Standard: Abzeichen-Name enthält „Creator Economy“ und „Seller“) <input name="badges" maxlength="400" value="' . e(setting('mkt_seller_badges', '')) . '"></label><button class="btn btn-sm btn-gold">Speichern</button>') ?>
            <?php $sl = msl_list(); if (!$sl): ?><p class="muted">Noch niemand hat das Recht über eine Rolle.</p><?php else: ?>
            <table class="mka-tbl"><thead><tr><th>Konto</th><th>Quelle</th><th>Letzte Abzeichen-Prüfung</th></tr></thead><tbody>
            <?php foreach ($sl as $x): ?><tr><td><?= e($x['name']) ?></td><td><?= e(MSL_SOURCE_LABEL[$x['source']] ?? $x['source']) ?></td><td><?= $x['checked'] ? e(date('d.m.Y H:i', $x['checked'])) . (msl_expired($x['checked']) ? ' <span class="mka-chip warn">veraltet</span>' : '') : '<span class="muted">–</span>' ?></td></tr><?php endforeach; ?>
            </tbody></table><?php endif; ?>
        </div>

        <div class="panel sz-xl">
            <div class="panel-title"><span>// Assets (<?= count($assets) ?>)</span><a class="btn btn-sm" href="assets.php">Asset-Sammlung öffnen</a></div>
            <?php if (!$assets): ?><p class="muted">Nichts zu prüfen.</p><?php else: ?>
            <table class="mka-tbl"><thead><tr><th>Asset</th><th>Lizenz &amp; Link</th><th>Aktion</th></tr></thead><tbody>
            <?php foreach ($assets as $a): ?>
                <tr><td><?= $a['status'] === 'hidden' ? '<span class="mka-chip warn">' . e(MKT_STATUS['hidden']) . '</span><br>' : '' ?><b><?= e($a['title']) ?></b> <span class="mka-chip"><?= e(MKT_ASSET_CATS[$a['category']] ?? $a['category']) ?></span><br>
                    <small class="muted">von <?= $user($a['owner']) ?><?= $a['author'] !== '' ? ' („' . e($a['author']) . '“)' : '' ?> · <?= date('d.m.Y H:i', $a['updated']) ?></small>
                    <?= $a['description'] !== '' ? '<p class="muted small">' . nl2br(e($a['description'])) . '</p>' : '' ?>
                    <?php if ($a['preview'] !== ''): ?><img src="assets.php?img=<?= (int)$a['id'] ?>" alt="Vorschau: <?= e($a['title']) ?>" style="max-width:220px;border-radius:6px" loading="lazy"><?php endif; ?></td>
                    <td><b><?= e(MKT_LICENCES[$a['licence']][0] ?? $a['licence']) ?></b><?= $a['licence_text'] !== '' ? '<details><summary>Bedingungen</summary><p class="muted small">' . nl2br(e($a['licence_text'])) . '</p></details>' : '' ?>
                        <br><a href="<?= e($a['url']) ?>" target="_blank" rel="noopener nofollow noreferrer"><?= e(mb_strimwidth($a['url'], 0, 60, '…')) ?> ↗</a></td>
                    <td><?= mkt_admin_decide(['type' => 'asset', 'id' => $a['id']]) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
        </div>

        <div class="panel sz-m">
            <div class="panel-title"><span>// Plugins (<?= count($plugins) ?>)</span></div>
            <p class="muted small">Vor der Freigabe: Paket herunterladen, Code lesen (besonders bei „Internet-Zugriff“ und „VRChat-Gruppen“), Rechte mit der Beschreibung vergleichen.</p>
            <?php if (!$plugins): ?><p class="muted">Nichts zu prüfen.</p><?php endif; ?>
            <?php foreach ($plugins as $p): ?>
                <div style="border-top:1px solid var(--border-color);padding:8px 0">
                    <b><?= gn_sym((string)$p['icon']) . ' ' . e($p['name']) ?></b> <?= e($p['version']) ?> <small class="muted"><?= e($p['id']) ?> · <?= e($p['author']) ?></small><br>
                    <?php foreach ($p['permissions'] as $perm): ?><span class="mka-chip warn"><?= e((MK_PERMS[$perm][0] ?? '') . ' ' . (MK_PERMS[$perm][1] ?? $perm)) ?></span><?php endforeach; ?>
                    <p class="muted small"><?= e($p['description']) ?></p>
                    <div class="mka-acts"><a class="btn btn-sm" href="market.php?dl=<?= e(rawurlencode($p['id'])) ?>&amp;v=<?= e(rawurlencode($p['version'])) ?>">Paket</a><?= mkt_admin_decide(['type' => 'plugin', 'ref' => $p['id'], 'version' => $p['version']]) ?></div>
                </div>
            <?php endforeach; ?>
            <p class="mka-sha">Signaturschlüssel (öffentlich): <?= e(mk_public_key()) ?></p>
        </div>

        <div class="panel sz-m">
            <div class="panel-title"><span>// Themes (<?= count($themes) ?>)</span></div>
            <?php if (!$themes): ?><p class="muted">Nichts zu prüfen.</p><?php endif; ?>
            <?php foreach ($themes as $t): ?>
                <div style="border-top:1px solid var(--border-color);padding:8px 0;display:grid;gap:6px">
                    <div style="display:flex;gap:6px;flex-wrap:wrap" aria-hidden="true"><?php foreach ($t['colors'] as $k => $c): ?><span title="<?= e($k) ?>" style="width:22px;height:22px;border-radius:4px;border:1px solid var(--border-color);background:<?= e($c) ?>"></span><?php endforeach; ?></div>
                    <b><?= e($t['name']) ?></b> <small class="muted"><?= e($t['id']) ?> · <?= e($t['author']) ?> · <?= $t['scheme'] === 'light' ? 'hell' : 'dunkel' ?> · Kontrast <?= e(number_format(tm_contrast($t['colors']['text'], $t['colors']['bg']), 1, ',', '')) ?> : 1</small>
                    <?= mkt_admin_decide(['type' => 'theme', 'ref' => $t['id']]) ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="panel sz-m">
            <div class="panel-title"><span>// Szenen-Schlüssel</span></div>
            <p class="muted small">Szenen müssen signiert sein. Der erste Upload bindet den Schlüssel an das Konto; danach nimmt der Marktplatz nur noch diesen. Zurücksetzen nur, wenn jemand sein Gerät/seinen Schlüssel verloren hat.</p>
            <?php $keys = mkt_scene_keys(); if (!$keys): ?><p class="muted">Noch keine Schlüssel gespeichert.</p><?php else: ?>
            <table class="mka-tbl"><thead><tr><th>Konto</th><th>Fingerabdruck</th><th></th></tr></thead><tbody>
            <?php foreach ($keys as $k): ?><tr><td><?= e((string)($k['username'] ?? '#' . $k['user_id'])) ?><br><small class="muted">„<?= e((string)$k['name']) ?>“ · <?= date('d.m.Y', (int)$k['created']) ?></small></td><td class="mka-sha"><?= e((string)$k['fp']) ?></td>
                <td><?= mkt_admin_form('mkt_key_reset', ['user' => $k['user_id']], '<button class="btn btn-sm btn-danger" aria-label="Schlüssel von ' . e((string)($k['username'] ?? '')) . ' zurücksetzen">Zurücksetzen</button>') ?></td></tr><?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
        </div>

        <div class="panel sz-m">
            <div class="panel-title"><span>// Einstellungen</span></div>
            <?= mkt_admin_form('mkt_settings', [], '<div class="mka-set">'
                . '<label><input type="checkbox" name="pkg_on" value="1"' . ($cfg['pkg_on'] ? ' checked' : '') . '> Automationen und OSC-Szenen annehmen</label>'
                . '<label><input type="checkbox" name="assets_on" value="1"' . ($cfg['assets_on'] ? ' checked' : '') . '> Asset-Sammlung eingeschaltet</label>'
                . '<label><input type="checkbox" name="assets_review" value="1"' . ($cfg['assets_review'] ? ' checked' : '') . '> Assets vor der Veröffentlichung prüfen</label>'
                . '<label>Einsendungen je Konto und Tag <input type="number" name="daily_max" min="1" max="100" value="' . (int)$cfg['daily_max'] . '"></label>'
                . '<label>Automatisch sperren ab <input type="number" name="report_hide" min="0" max="50" value="' . (int)$cfg['report_hide'] . '"> Meldungen (0 = aus)</label>'
                . '<p class="muted small">Automationen und Szenen werden immer geprüft (außer von Prüfern). Automatisch gesperrt werden nur Pakete und Assets – Plugins und Themes landen bei Meldungen in der Warteschlange oben. 18+-Inhalte sind im Marktplatz grundsätzlich nicht erlaubt.</p>'
                . '<div><button class="btn btn-sm btn-gold">Speichern</button></div></div>', ' style="display:block"') ?>
        </div>
    </div>
    <?php
}
