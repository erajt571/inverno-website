<?php

namespace App\Console\Commands;

use App\Catalogue\Film;
use App\Operations\Heartbeat;
use App\Operations\Pause;
use Illuminate\Console\Command;
use Throwable;

final class PrepareFilm extends Command
{
    protected $signature = 'catalogue:film';

    protected $description = 'Process one queued silent campaign film on a qualified media worker';

    public function handle(): int
    {
        if (Pause::active()) {
            $this->warn('Paused after a restore. Run ops:resume once the copy is verified.');

            return self::FAILURE;
        }
        try {
            $worked = Film::work();
        } catch (Throwable $e) {
            Heartbeat::failed('film', 'error');
            throw $e;
        }
        Heartbeat::ok('film');
        $this->info($worked ? 'Film attempt finished. Check Studio for its result.' : 'No film waiting.');

        return self::SUCCESS;
    }
}
