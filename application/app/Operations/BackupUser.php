<?php

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Support\Facades\DB;

// A backup reads triggers, which needs a privilege the website's own database user must not have. When
// BACKUP_DB_USERNAME is set, the commands that back up use that user, for their own process only.
final class BackupUser
{
    public static function adopt(): void
    {
        $user = config('operations.backup.username');
        if (is_string($user) && $user !== '') {
            config(['database.connections.mariadb.username' => $user, 'database.connections.mariadb.password' => config('operations.backup.password')]);
            DB::purge('mariadb');
        }
    }
}
