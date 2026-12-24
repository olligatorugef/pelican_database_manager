<?php

namespace Xolli\DatabaseManager\Support;

use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;

/**
 * Subuser permissions of the plugin, shown in the panel's own "Users" page.
 * Each one works together with the panel's database permissions: both are needed.
 * Server owners and admins who can update the server always pass, as for every panel permission.
 */
final class Permissions
{
    public const GROUP = 'database-manager';

    public const VIEW = 'database-manager.view';
    public const EXPORT = 'database-manager.export';
    public const SQL = 'database-manager.sql';
    public const EDIT = 'database-manager.edit';
    public const IMPORT = 'database-manager.import';

    public static function register(): void
    {
        Subuser::registerCustomPermissions(self::GROUP, ['view', 'export', 'sql', 'edit', 'import'], 'database-manager::permissions', 'tabler-database-cog');
    }

    /** Open the manager and read: the panel's "read" and "view password" are needed too. */
    public static function canView(User $user, Server $server): bool
    {
        return $user->can(self::VIEW, $server)
            && $user->can(SubuserPermission::DatabaseRead, $server)
            && $user->can(SubuserPermission::DatabaseViewPassword, $server);
    }

    /** Change rows and structure: also needs the panel's "update database". */
    public static function canEdit(User $user, Server $server): bool
    {
        return self::canView($user, $server) && $user->can(self::EDIT, $server) && $user->can(SubuserPermission::DatabaseUpdate, $server);
    }

    /** Use the SQL console. Without canEdit it is read only. */
    public static function canSql(User $user, Server $server): bool
    {
        return self::canView($user, $server) && $user->can(self::SQL, $server);
    }

    public static function canImport(User $user, Server $server): bool
    {
        return self::canView($user, $server) && $user->can(self::IMPORT, $server) && $user->can(SubuserPermission::DatabaseUpdate, $server);
    }

    public static function canExport(User $user, Server $server): bool
    {
        return self::canView($user, $server) && $user->can(self::EXPORT, $server);
    }
}
