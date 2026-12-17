<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Catalogue\MediaStore;
use App\Operations\Backup;
use App\Operations\BackupFailure;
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
        if ($state !== null && ! $state->paused) {
            $this->info('Service is not paused.');

            return self::SUCCESS;
        }
        // No state row, or no completion marker: the load stopped part way.
        if ($state === null || $state->restored_from === null) {
            $this->error('This restore did not finish. Restore again into an empty database.');

            return self::FAILURE;
        }
        // Checked, not asked: each refusal names the step still outstanding.
        if (config('commerce.restore_epoch') !== (int) $state->guest_epoch_floor) {
            $this->error("Set GUEST_RESTORE_EPOCH to $state->guest_epoch_floor, the epoch this restore recorded.");

            return self::FAILURE;
        }
        // Restore removed every passkey, so any passkey now was enrolled after it.
        $grant = DB::table('first_owner')->where('id', 1)->first();
        if (! DB::table('passkeys')->where('user_id', 1)->exists() || ($grant !== null && $grant->expires > now()->timestamp)) {
            $this->error('Re-enrol the verified owner first: owner:access recover, then finish enrolment on their device.');

            return self::FAILURE;
        }
        try {
            $missing = array_filter(Backup::inventory(DB::connection()), fn ($o) => ! MediaStore::intact($o['digest'], $o['bytes']));
        } catch (BackupFailure) {
            $missing = [true];
        }
        if ($missing !== []) {
            $this->error(count($missing).' media objects are missing or damaged. Move the restored media folder into storage/app/private/catalogue.');

            return self::FAILURE;
        }
        if (! $this->confirm("Restore of $state->restored_from reconciled with the owner and verified?")) {
            return self::FAILURE;
        }
        DB::table('ops_state')->where('id', 1)->update(['paused' => false]);
        Log::warning('ops.service.resumed');
        $this->info('Writes resumed. Checkout and film publication keep their own separate gates.');

        return self::SUCCESS;
    }
}
