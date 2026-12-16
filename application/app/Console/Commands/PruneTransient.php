<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Heartbeat;
use App\Operations\Transient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PruneTransient extends Command
{
    protected $signature = 'ops:prune {--apply : Remove the reported rows} {--batch=500} {--batches=20}';

    protected $description = 'Report, or remove in bounded batches, expired transient rows only';

    public function handle(): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        $batches = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($batch === false || $batches === false) {
            $this->error('Batch size must be 1-5000 and batch count 1-1000.');

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');
        try {
            $result = Transient::prune($apply, $batch, $batches);
        } catch (Throwable $e) {
            if ($apply) {
                Heartbeat::failed('prune', 'error');
            }
            Log::error('ops.prune.failed');
            throw $e;
        }
        foreach ($result as $name => $count) {
            $this->line($name.': '.$count.($apply ? ' removed' : ' eligible'));
        }
        if ($apply) {
            Heartbeat::ok('prune');
        } else {
            $this->line('Dry run. Nothing was removed.');
        }

        return self::SUCCESS;
    }
}
