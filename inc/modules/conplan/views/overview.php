<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$h = con_headline($con, $r);
$next = con_next($con, $r);
$base = max($r['budget'], $r['my'], 1);
$keys = array_filter(array_keys(CON_CATS), function ($k) use ($r) { return ($r['my_by_cat'][$k] ?? 0) > 0 || ($r['plan_by_cat'][$k] ?? 0) > 0; });
// Karten der zweiten Reihe (je M); bei ungerader Zahl wird die letzte XL – so bleibt nie ein Loch
$cards = $keys ? ['next', 'cats'] : ['next'];   // ohne Kosten keine leere Vergleichskarte
if ($r['by_day']) $cards[] = 'days';
$cards[] = 'forecast';
?>
<div class="cn-grid nx-masonry">
    <div class="panel sz-xl cn-hero ph-<?php echo e($h['phase']); ?><?php echo $h['over'] ? ' over' : ''; ?>">
        <p class="cn-hero-label"><?php echo e($h['label']); ?></p>
        <?php if ($h['value'] !== null): ?><p class="cn-hero-value" data-headline><?php echo con_money($h['value']); ?></p><?php endif; ?>
        <p class="cn-hero-sub"><?php echo e($h['sub']); ?></p>
        <?php if (!$con['expenses'] && isset($tabs['start'])): ?><p><a href="#start" data-tabjump="start" class="btn btn-sm">Was kostet mich die Con? – Schnellstart</a></p><?php endif; ?>
        <div class="cn-budgetbar" aria-hidden="true">
            <i class="paid" style="width: <?php echo round($r['my_paid'] / $base * 100, 2); ?>%;"></i>
            <i class="open" style="width: <?php echo round($r['my_open'] / $base * 100, 2); ?>%;"></i>
            <i class="planned" style="width: <?php echo round($r['my_planned'] / $base * 100, 2); ?>%;"></i>
            <?php if ($r['budget'] > 0 && $r['my'] > $r['budget']): ?><span class="cn-over" style="left: <?php echo round($r['budget'] / $base * 100, 2); ?>%;"></span><?php endif; ?>
        </div>
        <ul class="cn-legend">
            <li><i class="paid"></i> <span>Bezahlt</span> <b><?php echo con_money($r['my_paid']); ?></b></li>
            <li><i class="open"></i> <span>Offen</span> <b><?php echo con_money($r['my_open']); ?></b></li>
            <li><i class="planned"></i> <span>Geplant</span> <b><?php echo con_money($r['my_planned']); ?></b></li>
            <li><?php echo $r['budget'] > 0 ? '<b>' . round($r['ratio']) . ' %</b> <span>vom Budget</span> <b>' . con_money($r['budget']) . '</b>' : '<span>kein Budget gesetzt</span>'; ?></li>
        </ul>
    </div>

    <div class="panel sz-s cn-kpi"><span>Meine Kosten</span><b><?php echo con_money($r['my']); ?></b><small><?php echo count($con['people']) > 1 ? 'Gruppe gesamt ' . con_money($r['total']) : 'inklusive geplanter'; ?></small></div>
    <div class="panel sz-s cn-kpi"><span>Schon bezahlt</span><b><?php echo con_money($r['my_paid']); ?></b><small><?php echo $r['deposit_open'] > 0 ? 'Pfand hinterlegt ' . con_money($r['deposit_open']) : 'mein Anteil'; ?></small></div>
    <div class="panel sz-s cn-kpi"><span>Noch offen</span><b><?php echo con_money($r['my_open']); ?></b><small><?php echo $r['dues'] && $r['dues'][0]['due'] ? 'nächste Fälligkeit ' . e($de($r['dues'][0]['due'])) : 'gebucht, nicht bezahlt'; ?></small></div>
    <div class="panel sz-s cn-kpi<?php echo $r['budget'] > 0 && $r['rest'] < 0 ? ' over' : ''; ?>"><span>Budget-Rest</span><b><?php echo $r['budget'] > 0 ? con_money($r['rest']) : '–'; ?></b><small><?php echo $r['budget'] > 0 && $d['days'] ? 'pro Tag ' . con_money(intdiv(max(0, $r['rest']), $d['days'])) : 'Budget unter „Bearbeiten“ setzen'; ?></small></div>

    <?php foreach ($cards as $i => $card): $cls = count($cards) % 2 && $i === count($cards) - 1 ? 'sz-xl' : 'sz-m'; ?>
        <?php if ($card === 'next'): ?>
            <div class="panel <?php echo $cls; ?>">
                <h2 class="panel-title">Als Nächstes</h2>
                <?php if (!$next): ?><p class="cn-empty">Nichts Dringendes.</p><?php endif; ?>
                <ul class="cn-next">
                    <?php foreach (array_slice($next, 0, 8) as $n): ?>
                        <li class="<?php echo $n['late'] ? 'late' : ''; ?>">
                            <span class="cn-next-ic" aria-hidden="true"><?php echo gn_ui(['due' => 'sanduhr', 'cancel' => 'warnung', 'pack' => 'paket', 'settle' => 'personen', 'task' => 'haken'][$n['kind']]); ?></span>
                            <span class="cn-next-t"><?php
                                if ($n['kind'] === 'due') echo '<b data-no-i18n>' . e($n['title']) . '</b><small>' . ($n['date'] ? ($n['late'] ? 'überfällig seit ' : 'fällig ') . e($de($n['date'])) : 'ohne Fälligkeit') . '</small>';
                                elseif ($n['kind'] === 'cancel') echo '<b data-no-i18n>' . e($n['title']) . '</b><small>kostenlos stornierbar bis ' . e($de($n['date'])) . '</small>';
                                elseif ($n['kind'] === 'task') echo '<b data-no-i18n>' . e($n['title']) . '</b><small>' . ($n['late'] ? 'überfällig seit ' : 'Aufgabe bis ') . e($de($n['date'])) . '</small>';
                                elseif ($n['kind'] === 'pack') echo '<b>Packliste</b><small>' . (int)$n['count'] . ' Punkte noch offen</small>';
                                else echo '<b data-no-i18n>' . e($n['title']) . '</b><small>Ausgleichszahlung offen</small>'; ?></span>
                            <?php if ($n['cents'] !== null): ?><b class="cn-amt"><?php echo con_money($n['cents']); ?></b><?php endif; ?>
                            <?php if ($n['kind'] === 'due') echo con_btn('exp_status', $cf + ['id' => $n['id'], 'status' => 'paid', 'tab' => 'overview'], gn_ui('haken'), 'Als bezahlt markieren', 'ic');
                                  elseif ($n['kind'] === 'task') echo con_btn('task_toggle', $cf + ['id' => $n['id'], 'tab' => 'overview'], gn_ui('haken'), 'Aufgabe erledigt', 'ic');
                                  elseif ($n['kind'] === 'pack' && isset($tabs['pack'])) echo '<a class="ic" href="#pack" data-tabjump="pack" aria-label="Zur Packliste">' . gn_ui('weiter') . '</a>';
                                  elseif ($n['kind'] === 'settle' && isset($tabs['group'])) echo '<a class="ic" href="#group" data-tabjump="group" aria-label="Zum Ausgleich">' . gn_ui('weiter') . '</a>'; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <ul class="cn-mini-stats">
                    <?php if (isset($tabs['pack'])): ?><li><a href="#pack" data-tabjump="pack"><span>Packliste</span> <b><?php echo $r['pack'][0]; ?>/<?php echo $r['pack'][1]; ?></b></a></li><?php endif; ?>
                    <?php if (isset($tabs['wish'])): ?><li><a href="#wish" data-tabjump="wish"><span>Wunschliste</span> <b><?php echo $r['wish_count']; ?> · <?php echo con_money($r['wish_open']); ?></b></a></li><?php endif; ?>
                    <?php if (isset($tabs['schedule'])): ?><li><a href="#schedule" data-tabjump="schedule"><span>Termine</span> <b><?php echo count($con['schedule']); ?></b></a></li><?php endif; ?>
                    <?php if (isset($tabs['group'])): ?><li><a href="#group" data-tabjump="group"><span>Personen</span> <b><?php echo count($con['people']); ?></b></a></li><?php endif; ?>
                </ul>
            </div>
        <?php elseif ($card === 'cats'): ?>
            <div class="panel <?php echo $cls; ?>">
                <h2 class="panel-title"><span>Plan und Wirklichkeit</span> <button type="button" class="btn btn-sm" data-open="budgetModal">Budgets je Kategorie</button></h2>
                <?php
                    $mx = 1; foreach ($keys as $k) $mx = max($mx, $r['actual_by_cat'][$k] ?? 0, $r['plan_by_cat'][$k] ?? 0);
                    foreach ($keys as $k): $act = $r['actual_by_cat'][$k] ?? 0; $plan = $r['plan_by_cat'][$k] ?? 0; $all = $r['my_by_cat'][$k] ?? 0;
                        $rest = $all > $act ? ($act ? '(' . con_money($all - $act) . ' noch nicht gebucht)' : '(noch nicht gebucht)') : '';
                        $text = '<b>' . con_money($act) . '</b>' . ($plan ? ' <small>von ' . con_money($plan) . '</small>' : '') . ($rest !== '' ? ' <small>' . $rest . '</small>' : '') . ($plan && $act > $plan ? ' <small class="neg">' . con_money($act - $plan) . ' drüber</small>' : '');
                        echo con_hbar(gn_ui(CON_CATS[$k][0]) . ' <span>' . e(CON_CATS[$k][1]) . '</span>', $act, $mx, $text, $plan && $act > $plan ? 'over' : '', $plan);
                    endforeach; ?>
                <p class="muted small">Balken: gebucht oder bezahlt. Strich: Plan.</p>
            </div>
        <?php elseif ($card === 'days'): $mxd = max(1, max($r['by_day'])); ?>
            <div class="panel <?php echo $cls; ?>">
                <h2 class="panel-title">Ausgaben pro Tag</h2>
                <?php foreach (array_slice($r['by_day'], -10, null, true) as $day => $val) echo con_hbar('<span>' . e($de((string)$day)) . '</span>', $val, $mxd, '<b>' . con_money($val) . '</b>'); ?>
                <p class="muted small">Alle Personen, gebucht oder bezahlt.</p>
            </div>
        <?php else: ?>
            <div class="panel <?php echo $cls; ?>">
                <h2 class="panel-title"><span>Prognose</span><?php if (!$keys): ?> <button type="button" class="btn btn-sm" data-open="budgetModal">Budgets je Kategorie</button><?php endif; ?></h2>
                <dl class="cn-dl">
                    <dt>Gebucht und bezahlt</dt><dd><?php echo con_money($r['my_paid'] + $r['my_open']); ?></dd>
                    <dt>Noch geschätzt</dt><dd><?php echo con_money($r['my_planned']); ?></dd>
                    <dt>Puffer <?php echo $r['buffer_pct']; ?> %</dt><dd><?php echo con_money($r['forecast'] - $r['my']); ?></dd>
                    <dt class="sum">Prognose</dt><dd class="sum"><?php echo con_money($r['forecast']); ?></dd>
                    <?php if ($r['budget'] > 0): ?><dt>Budget minus Prognose</dt><dd class="<?php echo $r['budget'] < $r['forecast'] ? 'neg' : ''; ?>"><?php echo con_money($r['budget'] - $r['forecast']); ?></dd><?php endif; ?>
                    <?php if ($r['wish_open'] > 0): ?><dt>Wunschliste offen</dt><dd><?php echo con_money($r['wish_open']); ?></dd><?php endif; ?>
                    <?php if ($r['save_week'] !== null && $r['need'] > 0): ?><dt>Sparziel pro Woche</dt><dd><?php echo con_money($r['save_week']); ?></dd><?php endif; ?>
                </dl>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
