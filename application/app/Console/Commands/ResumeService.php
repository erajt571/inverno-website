<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ResumeService extends Command
{
    protected $signature = 'ops:resume';

    protected $description = 'Re-enable writes, the worker and checkout gates on a verified restored copy';

    public function handle(): int
    {
        $state = DB::table('ops_state')->where('id', 1)->first();
        if ($state === null || ! $state->paused) {
            $this->info('Service is not paused.');

            return self::SUCCESS;
        }
        if ($state->restored_from === null) {
            $this->error('This restore did not finish. Restore again into an empty database.');

            return self::FAILURE;
        }
        if (! $this->confirm("Restore of $state->restored_from verified and GUEST_RESTORE_EPOCH set to at least $state->guest_epoch_floor?")) {
            return self::FAILURE;
        }
        DB::table('ops_state')->where('id', 1)->update(['paused' => false]);
        Log::warning('ops.service.resumed');
        $this->info('Writes resumed. Checkout and film publication keep their own separate gates.');

        return self::SUCCESS;
    }
}
