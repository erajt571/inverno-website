<?php

namespace App\Console\Commands;

use App\Identity\FirstOwner;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

final class EnrolOwner extends Command
{
    protected $signature = 'studio:enrol';

    protected $description = 'Supervised first passkey enrolment for a verified owner';

    public function handle(FirstOwner $first): int
    {
        if (User::query()->exists() || ! $this->confirm('Owner identity independently verified and first enrolment authorized?')) {
            return self::FAILURE;
        }

        try {
            $grant = $first->issue();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($grant === null) {
            return self::FAILURE;
        }

        $this->line('Open https://'.config('app.studio').'/enrol on the verified owner’s device.');
        $this->line('Transfer privately. One use within 10 minutes. Reissue cancels previous setup.');
        $this->line($grant);

        return self::SUCCESS;
    }
}
