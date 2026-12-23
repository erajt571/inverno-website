<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Backup;
use App\Operations\BackupFailure;
use App\Operations\BackupUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RunBackup extends Command
{
    protected $signature = 'ops:backup {--prune : List verified backups outside provisional retention} {--apply : With --prune and BACKUP_RETENTION=true, delete them}';

    protected $description = 'Write one encrypted, signed backup of a consistent database snapshot and private media';

    public function handle(): int
    {
        BackupUser::adopt();
        if ($this->option('prune')) {
            return $this->prune();
        }
        try {
            $result = Backup::run();
        } catch (BackupFailure $e) {
            Log::error('ops.backup.failed');
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Backup {$result['id']}: {$result['tables']} tables, {$result['rows']} rows, {$result['media']} media objects, {$result['bytes']} bytes.");

        return self::SUCCESS;
    }

    // Nothing removes a backup by itself. This deletion, run by hand, is off until the retention period
    // has legal approval (BACKUP_RETENTION=true).
    private function prune(): int
    {
        $apply = $this->option('apply') && config('operations.backup.retention') === true;
        try {
            $lock = $apply ? Backup::lease() : null;
            try {
                foreach (Backup::expired() as $id) {
                    if ($lock !== null) {
                        Backup::held($lock);
                        Backup::remove(Backup::config()['path'].'/'.$id);
                        DB::table('ops_backups')->where('id', $id)->where('state', 'verified')->update(['state' => 'pruned']);
                    }
                    $this->line(($apply ? 'Removed ' : 'Outside retention ').$id);
                }
            } finally {
                $lock?->release();
            }
        } catch (BackupFailure $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('apply') && ! $apply) {
            $this->warn('Retention deletion is disabled until BACKUP_RETENTION=true. Nothing was removed.');
        }

        return self::SUCCESS;
    }
}
