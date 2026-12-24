<?php

namespace Xolli\DatabaseManager\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Xolli\DatabaseManager\Http\Controllers\ExportController;
use Xolli\DatabaseManager\Mcp\DatabaseManagerTools;
use Xolli\DatabaseManager\Support\Permissions;

class DatabaseManagerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Our own subuser permissions, next to the panel's in Server → Users.
        Permissions::register();

        // The activity log reads its texts from the panel's activity.php: ours is merged into it.
        $this->callAfterResolving('translator', function ($translator) {
            $translator->addPath(dirname(__DIR__, 2) . '/resources/activity-lang');
        });
    }

    public function boot(): void
    {
        // Exports are streamed by a plain route so large dumps never pass through Livewire.
        // The link is signed, short-lived and re-checks the user's permissions.
        Route::middleware(['web', 'auth', 'signed'])
            ->get('/database-manager/export/{database}', ExportController::class)
            ->name('database-manager.export');

        // With the Pelican MCP plugin installed, offer SQL tools through its documented
        // extension point. In boot(): every plugin is loaded by then, whatever the order.
        $registry = 'Xolli\\PelicanMcp\\Mcp\\ToolRegistry';
        if (class_exists($registry) && property_exists($registry, 'groups') && !in_array(DatabaseManagerTools::class, $registry::$groups, true)) {
            $registry::$groups[] = DatabaseManagerTools::class;
        }
    }
}
