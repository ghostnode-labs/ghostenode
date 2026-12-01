<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * Hängt „Vorhandenes Konto hinzufügen“ als Kopf-Aktion an die Seite Server → Benutzer (ListSubusers) – eigene Umsetzung.
 * Erweiterungspunkt von Pelican v1.0.0-rc.4: App\Traits\Filament\CanCustomizeHeaderActions::registerCustomHeaderActions()
 * (so hängen auch die offiziellen Plugins ihre Kopf-Aktionen ein, gelesen in github.com/pelican-dev/plugins, mclogs-uploader).
 * Fehlt der Erweiterungspunkt in einer anderen Panel-Fassung, macht das Plugin nichts (das Panel startet trotzdem).
 */

namespace GhostNode\Subusers\Providers;

use App\Enums\HeaderActionPosition;
use App\Filament\Server\Resources\Subusers\Pages\ListSubusers;
use GhostNode\Subusers\Filament\PickSubuserAction;
use Illuminate\Support\ServiceProvider;

class GhostNodeSubusersPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        if (!class_exists(ListSubusers::class) || !enum_exists(HeaderActionPosition::class)
            || !method_exists(ListSubusers::class, 'registerCustomHeaderActions')) {
            return;
        }

        ListSubusers::registerCustomHeaderActions(HeaderActionPosition::After, PickSubuserAction::make());
    }

    public function boot(): void {}
}
