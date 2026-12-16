<?php

namespace App\Console\Commands;

use App\Catalogue\Film;
use Illuminate\Console\Command;

final class PrepareFilm extends Command
{
    protected $signature = 'catalogue:film';

    protected $description = 'Process one queued silent campaign film on a qualified media worker';

    public function handle(): int
    {
        $this->info(Film::work() ? 'Film attempt finished. Check Studio for its result.' : 'No film waiting.');

        return self::SUCCESS;
    }
}
