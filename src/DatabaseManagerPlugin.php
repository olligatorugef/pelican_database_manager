<?php

namespace Xolli\DatabaseManager;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Xolli\DatabaseManager\Filament\Server\Pages\DatabaseManager;

class DatabaseManagerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'database-manager';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([DatabaseManager::class]);
    }

    public function boot(Panel $panel): void {}
}
