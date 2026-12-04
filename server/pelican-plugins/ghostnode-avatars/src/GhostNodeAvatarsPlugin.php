<?php
// SPDX-License-Identifier: AGPL-3.0-only – Copyright © GhostNode Labs

/*
 * GhostNode Avatars – Plugin-Klasse fürs Pelican-Panel. Eigene Umsetzung für GhostNode Labs.
 * Installiert und gepflegt von server/ghostnode-root.sh (Block „gn-avatar“, bei „ghostnode update“).
 * Die eigentliche Erweiterung meldet der ServiceProvider an (Providers/GhostNodeAvatarsPluginProvider.php);
 * keine Datenbank-Tabellen, keine Migrationen, keine Einstellungen.
 */

namespace GhostNode\Avatars;

use Filament\Contracts\Plugin;
use Filament\Panel;

class GhostNodeAvatarsPlugin implements Plugin
{
    public function getId(): string
    {
        return 'ghostnode-avatars';
    }

    public function register(Panel $panel): void {}

    public function boot(Panel $panel): void {}
}
