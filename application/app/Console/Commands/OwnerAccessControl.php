<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Identity\Emergency;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class OwnerAccessControl extends Command
{
    protected $signature = 'owner:access {action : list, lock or recover} {--keep= : Passkey id to keep when locking}';

    protected $description = 'Supervised emergency session revocation and verified lost-device recovery for the Studio owner';

    public function handle(): int
    {
        $action = $this->argument('action');
        if ($action === 'list') {
            foreach (DB::table('passkeys')->where('user_id', 1)->orderBy('id')->get(['id', 'name', 'created_at', 'last_used_at']) as $key) {
                $this->line("#$key->id $key->name, added $key->created_at, last used ".($key->last_used_at ?? 'never'));
            }
            $this->line(DB::table('sessions')->whereNotNull('user_id')->count().' signed-in sessions');

            return self::SUCCESS;
        }
        $keep = $this->option('keep');
        if (! in_array($action, ['lock', 'recover'], true) || ($keep !== null && (! ctype_digit($keep) || $action !== 'lock'))) {
            $this->error('Use list, lock [--keep=<passkey id>] or recover.');

            return self::INVALID;
        }
        try {
            if ($action === 'lock') {
                $scope = $keep === null ? 'every Studio session' : "every Studio session and every passkey except #$keep";
                if (! $this->confirm("Owner or custodian verified, and revoking $scope authorized?")) {
                    return self::FAILURE;
                }
                $result = Emergency::lock($keep === null ? null : (int) $keep);
                Log::warning('security.owner.locked');
                $this->info("Revoked {$result['sessions']} sessions and {$result['passkeys']} passkeys. Every device must sign in again.");

                return self::SUCCESS;
            }
            if (! $this->confirm('Owner identity independently verified by the custodian, and full recovery authorized? Every passkey and session will be revoked.')) {
                return self::FAILURE;
            }
            $grant = Emergency::recover();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        Log::warning('security.owner.locked');
        $this->line('Open https://'.config('app.studio').'/enrol on the verified owner’s device.');
        $this->line('Transfer privately. One use within 10 minutes. Add a backup passkey right after.');
        $this->line($grant);

        return self::SUCCESS;
    }
}
