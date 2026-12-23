<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Backup;
use App\Operations\BackupCopy;
use App\Operations\BackupFailure;
use App\Operations\BackupUser;
use App\Operations\Cron;
use App\Operations\Heartbeat;
use App\Operations\Transient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RunCron extends Command
{
    protected $signature = 'ops:cron';

    protected $description = 'Do the background work that is due, once, then stop. The host cron runs this';

    public function handle(): int
    {
        if ($this->laravel->isDownForMaintenance()) {
            return self::SUCCESS;
        }
        BackupUser::adopt();
        $jobs = ['prune' => fn () => $this->recorded('prune', fn () => Transient::prune(true, 500, 20))];
        if (config('operations.backup.enabled') === true) {
            // Six-hourly copies aim well inside the 24-hour maximum. Status alerts when one is missed.
            $jobs['backup'] = fn () => Backup::run();
            if (BackupCopy::enabled()) {
                $jobs['copy'] = fn () => $this->recorded('copy', fn () => BackupCopy::run());
            }
        }
        $failed = [];
        foreach ($jobs as $name => $work) {
            // Maintenance mode that began during this run stops the next job from starting.
            if ($this->laravel->isDownForMaintenance()) {
                break;
            }
            if (in_array($result = Cron::job($name, $work), ['failed', 'lost'], true)) {
                Log::error('ops.'.$name.'.failed');
                $failed[] = "$name $result";
            }
        }
        // Silent when all is well, so cron mail means that something failed.
        if ($failed !== []) {
            $this->error('Background work: '.implode(', ', $failed).'. See ops:status.');
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function recorded(string $name, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            Heartbeat::failed($name, $e instanceof BackupFailure ? $e->reason : 'error');
            throw $e;
        }
        Heartbeat::ok($name);
    }
}
