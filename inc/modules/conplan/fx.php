<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Kursvorschlag der EZB über frankfurter.app (wie im Währungs-Widget, ohne Schlüssel, 6 Std. zwischengespeichert). Nur auf Klick;
 * die Kurse werden vorgeschlagen, gespeichert wird erst, was die Besitzerin im Formular bestätigt.
 */
require_once __DIR__ . '/../../core/widgets.php';

/** @return array ['date'=>…, 'rates'=>['USD'=>'0.92', …]] oder ['error'=>…] */
function con_fx_suggest(): array {
    try {
        if (isset($GLOBALS['__con_fx_fetch'])) $j = ($GLOBALS['__con_fx_fetch'])();
        else {
            $key = 'con_fx_cache';
            $c = json_decode(setting($key, ''), true);
            if (is_array($c) && ($c['t'] ?? 0) > time() - 6 * 3600) $j = $c['d'];
            else {
                require_once __DIR__ . '/../../core/netguard.php';
                $r = net_fetch('https://api.frankfurter.app/latest?from=EUR', ['connect' => 6, 'timeout' => 10, 'redirects' => 3, 'max' => 65536, 'agent' => 'GhostNodeDashboard/1.0 (widget)', 'headers' => ['Accept: application/json']]);
                $j = $r['code'] && $r['code'] < 400 ? json_decode((string)$r['body'], true) : null;
                if (is_array($j)) set_setting($key, json_encode(['t' => time(), 'd' => $j]));
            }
        }
        if (!is_array($j['rates'] ?? null)) return ['error' => 'Der Kursdienst ist gerade nicht erreichbar.'];
        $out = [];
        foreach (array_keys(CON_CURRENCIES) as $cur) {
            $per = (float)($j['rates'][$cur] ?? 0);
            if ($per > 0 && con_rate_str(1 / $per) !== '') $out[$cur] = con_rate_str(1 / $per);
        }
        return ['date' => con_date((string)($j['date'] ?? '')), 'rates' => $out];
    } catch (Throwable $e) {
        return ['error' => 'Der Kursdienst ist gerade nicht erreichbar.'];
    }
}
