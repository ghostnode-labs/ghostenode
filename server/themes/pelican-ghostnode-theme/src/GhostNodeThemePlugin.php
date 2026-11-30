<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * GhostNode-Look für das Pelican-Gameserver-Panel – eigene Umsetzung für GhostNode Labs.
 * Installiert und gepflegt von server/ghostnode-root.sh („ghostnode pelican theme an|aus“).
 *
 * Recherche (nur gelesen, nichts übernommen): Pelican Panel v1.0.0-rc.4 (AGPL-3.0) – app/Contracts/Plugins/HasTheme.php,
 * app/Services/Helpers/ThemeService.php, app/Models/Plugin.php; Aufbau eines Theme-Plugins aus github.com/pelican-dev/plugins
 * (nord-theme, plugin.json-Felder); Filament v5.11 – Filament\Support\Colors\ColorManager (wählt Textfarben selbst mit ≥ 4.5:1).
 *
 * Farbwerte aus den Website-Tokens assets/css/tokens.css (erzeugt von tools/build-tokens.php):
 * Thema „ghostnode“ (dunkel) und „light“ (Schnee). Cyan = Hauptakzent, Gold = Zweitakzent, Rot = Gefahr/Löschen.
 *
 * Wichtig: Dieses Plugin fasst die Datenbank NIE an (kein Model, keine Migration, keine Einstellung) – es liefert nur Farben
 * und ein kleines Stylesheet. So kann es den Start des Panels nicht wegen fehlender Tabellen abbrechen.
 */

namespace GhostNode\Theme;

use App\Contracts\Plugins\HasTheme;
use Filament\Enums\ThemeMode;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;

class GhostNodeThemePlugin implements HasTheme
{
    public function getId(): string
    {
        return 'ghostnode-theme';
    }

    public function register(Panel $panel): void
    {
        // GhostNode ist dunkel: Vorgabe „dunkel“ (jede Person kann im Benutzermenü weiter auf Hell/System umstellen)
        $panel->defaultThemeMode(ThemeMode::Dark);
    }

    public function boot(Panel $panel): void {}

    /** @return array<string, array<int|string, string|int>|string> */
    public function getThemeColors(): array
    {
        // Abstufungen: 950/900/800 = --gn-bg/--gn-surface/--gn-surface-2, 400 = --gn-muted (dunkel), 600 = --gn-muted (hell)
        $gray = [
            50 => '#edf1f7',
            100 => '#e2e8f0',
            200 => '#c5cfdc',
            300 => '#a9b5c5',
            400 => '#8696ab',
            500 => '#5d6b80',
            600 => '#4a586d',
            700 => '#3a4456',
            800 => '#121c2a',
            900 => '#0b121b',
            950 => '#040609',
        ];
        // Cyan: 400 = --gn-accent (dunkel), 600 = --gn-accent (hell)
        $cyan = [
            50 => '#ecfcfe',
            100 => '#d3f7fb',
            200 => '#a6eef6',
            300 => '#6fe2ee',
            400 => '#38d5e6',
            500 => '#1aa6bd',
            600 => '#07688a',
            700 => '#075670',
            800 => '#0a475c',
            900 => '#0b3a4b',
            950 => '#06232e',
        ];

        return [
            'gray' => $gray,
            'primary' => $cyan,
            'info' => $cyan,
            // Gold: 400 = --gn-accent-2 (dunkel), 700 = --gn-accent-2 (hell)
            'warning' => [
                50 => '#fef9ee',
                100 => '#fdf1da',
                200 => '#fae3b6',
                300 => '#f7d48f',
                400 => '#f3c262',
                500 => '#d99a2b',
                600 => '#a86a08',
                700 => '#8a5200',
                800 => '#6e4200',
                900 => '#5a3700',
                950 => '#352000',
            ],
            // Rot bleibt Rot: 400 = --gn-danger (dunkel), 600 = --gn-danger (hell)
            'danger' => [
                50 => '#fff1f1',
                100 => '#ffdede',
                200 => '#ffbcbc',
                300 => '#ff8a8a',
                400 => '#ff5555',
                500 => '#f03a3a',
                600 => '#b42020',
                700 => '#921a1a',
                800 => '#7a1818',
                900 => '#651717',
                950 => '#3b0909',
            ],
            'success' => Color::hex('#50fa7b'),   // --gn-success
        ];
    }

    public function getThemeFont(): ?string
    {
        // keine Web-Schrift von fremden Servern – die Schriftliste der Webseite steht im Stylesheet (--font-family)
        return null;
    }

    public function getThemeViteEntry(): string|array|null
    {
        // kein Vite-Build nötig (das Panel bräuchte sonst yarn/Node auf dem Server)
        return null;
    }

    /** @return array<string, \Closure> */
    public function getThemeRenderHooks(): array
    {
        // Das Panel ruft den Hook nur auf, solange dieses Thema aktiv ist (ThemeService::registerThemes)
        return [
            PanelsRenderHook::STYLES_AFTER => static fn (): string => self::styleTag(),
        ];
    }

    private static function styleTag(): string
    {
        static $html = null;
        if ($html === null) {
            $css = @file_get_contents(__DIR__ . '/../resources/css/ghostnode.css');
            // nur eigenes CSS; ein „</“ könnte das <style>-Element beenden → dann lieber gar nichts ausgeben
            $html = (is_string($css) && $css !== '' && !str_contains($css, '</')) ? '<style id="ghostnode-theme">' . $css . '</style>' : '';
        }

        return $html;
    }
}
