<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Archive;
use App\Operations\BackupFailure;
use App\Operations\Restore;
use Illuminate\Console\Command;
use RuntimeException;

// Run on the isolated restore host. BACKUP_SECRET_KEY is supplied only there.
final class RestoreBackup extends Command
{
    protected $signature = 'ops:restore {backup : Backup folder} {--connection=restore : Separate, empty database connection}
        {--media= : Separate, empty folder for media objects} {--guest-epoch= : Next guest epoch from the custodian record, above every one ever used}
        {--verify-only : Authenticate every byte and write nothing}';

    protected $description = 'Verify a backup, or restore it into a separate empty database that stays paused';

    public function handle(): int
    {
        $dir = rtrim((string) $this->argument('backup'), '/');
        try {
            $secret = Archive::key(config('operations.backup.secret_key'), SODIUM_CRYPTO_BOX_SECRETKEYBYTES, 'BACKUP_SECRET_KEY');
            $public = Archive::key(config('operations.backup.public_key'), SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'BACKUP_PUBLIC_KEY');
            $verify = Archive::key(config('operations.backup.verify_key'), SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'BACKUP_VERIFY_KEY');
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, $public);
        try {
            if ($this->option('verify-only')) {
                $manifest = Restore::verify($dir, $keypair, $verify)['manifest'];
                $this->info("Backup {$manifest['id']} verified: snapshot {$manifest['snapshot_at']} UTC, ".count($manifest['tables']).' tables, '.count($manifest['media']).' media objects.');

                return self::SUCCESS;
            }
            $media = $this->option('media');
            $epoch = $this->option('guest-epoch');
            if (! is_string($epoch) || ! preg_match('/\A[1-9][0-9]{0,8}\z/', $epoch)) {
                throw new BackupFailure('epoch');
            }
            if (! is_string($media) || $media === '') {
                throw new BackupFailure('target');
            }
            $result = Restore::load($dir, (string) $this->option('connection'), $media, $keypair, $verify, (int) $epoch);
        } catch (BackupFailure $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            sodium_memzero($keypair);
        }
        $this->info(sprintf('Restored %s in %.1fs: %d tables, %d rows, %d media objects.', $result['id'], $result['seconds'], $result['tables'], $result['rows'], $result['media']));
        $this->line("The copy is paused and every passkey is fenced. Record guest epoch {$result['floor']} as used, set GUEST_RESTORE_EPOCH={$result['floor']}, "
            .'move the media folder to storage/app/private/catalogue on the restored host, re-enrol the verified owner with owner:access recover, then run ops:resume.');

        return self::SUCCESS;
    }
}
