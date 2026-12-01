<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * GhostNode Subuser Picker – Plugin-Klasse fürs Server-Panel von Pelican. Eigene Umsetzung für GhostNode Labs.
 * Installiert und gepflegt von server/ghostnode-root.sh („ghostnode pelican subuser-picker an|aus“).
 * Die eigentliche Erweiterung hängt der ServiceProvider ein (Providers/GhostNodeSubusersPluginProvider.php);
 * keine Datenbank-Tabellen, keine Migrationen, keine Einstellungen.
 */

namespace GhostNode\Subusers;

use Filament\Contracts\Plugin;
use Filament\Panel;

class GhostNodeSubusersPlugin implements Plugin
{
    public function getId(): string
    {
        return 'ghostnode-subusers';
    }

    public function register(Panel $panel): void {}

    public function boot(Panel $panel): void {}
}
