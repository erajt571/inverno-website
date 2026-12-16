<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Integrity\Keys;
use App\Orders\LookupIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class LookupGeneration extends Command
{
    protected $signature = 'lookup:index {action : status, create, build or activate} {version? : Lookup key version}
        {--apply : Write a build batch} {--batch=200} {--batches=50}';

    protected $description = 'Create, build and activate a versioned search and duplicate index without touching sealed history';

    public function handle(): int
    {
        $action = $this->argument('action');
        if ($action === 'status') {
            $this->line('Configured key versions: '.(implode(', ', array_keys(Keys::lookup())) ?: 'none'));
            foreach (DB::table('lookup_generations')->orderBy('version')->get() as $g) {
                $this->line("Generation $g->version: $g->state, revisions to $g->revisions_done, orders to $g->orders_done");
            }

            return self::SUCCESS;
        }
        $version = filter_var($this->argument('version'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000]]);
        $batches = filter_var($this->option('batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if (! in_array($action, ['create', 'build', 'activate'], true) || $version === false || $batch === false || $batches === false) {
            $this->error('Use status, or create|build|activate with a version 1-65535, batch 1-2000 and batches 1-10000.');

            return self::INVALID;
        }
        try {
            if ($action === 'create') {
                LookupIndex::create($version);
                $this->info("Generation $version created. Order writes now maintain it; run build next.");
            } elseif ($action === 'build') {
                $apply = (bool) $this->option('apply');
                $result = LookupIndex::build($version, $apply, $batch, $batches);
                $this->info(($apply ? 'Projected' : 'Validated (dry run)')." {$result['revisions']} revisions and {$result['orders']} orders; {$result['remaining']} remaining.");
            } else {
                LookupIndex::activate($version);
                $this->info("Generation $version is active for search and duplicate signals.");
            }
        } catch (RuntimeException|HttpException $e) {
            Log::error('ops.lookup.failed');
            $this->error($e instanceof HttpException ? 'Lookup key missing or wrong for this generation.' : $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
