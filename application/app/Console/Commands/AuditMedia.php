<?php

namespace App\Console\Commands;

use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AuditMedia extends Command
{
    protected $signature = 'catalogue:media-audit {--quarantine : Move unreferenced files older than seven days to private quarantine}';

    protected $description = 'Verify the private local catalogue store against SQL without exposing any media';

    public function handle(): int
    {
        return MediaStore::exclusive(function () {
            $ids = DB::table('media')->pluck('id')->all();
            try {
                // A missing film object or a malformed film or format entry is damaged media, said as such.
                $films = MediaStore::complete($ids) ? Film::retained() : null;
            } catch (HttpExceptionInterface|\JsonException) {
                $films = null;
            }
            if ($films === null) {
                $this->error('Missing or damaged catalogue objects. Stop publication and restore the verified backup.');

                return self::FAILURE;
            }
            $known = DB::table('media_files')->distinct()->pluck('digest')->merge($films)->flip();
            $count = 0;
            $root = MediaStore::root();
            foreach (glob($root.'/[a-f0-9][a-f0-9]/*') ?: [] as $file) {
                $name = basename($file);
                if (! preg_match('/\A[a-f0-9]{64}(?:\.[a-f0-9]{24}\.part)?\z/', $name) || is_link($file) || is_link(dirname($file)) || ! is_file($file) || $known->has($name) || filemtime($file) > now()->subDays(7)->timestamp) {
                    continue;
                }
                $count++;
                if ($this->option('quarantine')) {
                    $dir = $root.'/quarantine';
                    if (! is_dir($dir)) {
                        mkdir($dir, 0700);
                    }
                    if (! rename($file, $dir.'/'.$name.'.'.bin2hex(random_bytes(6)))) {
                        return self::FAILURE;
                    }
                }
            }
            $this->info(count($ids).' assets verified. '.$count.' old unreferenced objects '.($this->option('quarantine') ? 'quarantined.' : 'found.'));

            return self::SUCCESS;
        });
    }
}
