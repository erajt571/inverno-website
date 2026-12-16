<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Status;
use Illuminate\Console\Command;

final class ServiceStatus extends Command
{
    protected $signature = 'ops:status {--json}';

    protected $description = 'Operator status of the clock, scheduled work, backups and refused access, without private data';

    public function handle(): int
    {
        $report = Status::report();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($report['checks'] as $check) {
                $this->line(str_pad($check['state'], 10).str_pad($check['name'], 13).$check['detail']);
            }
            $this->line('Overall: '.$report['state']);
        }

        return ['normal' => self::SUCCESS, 'attention' => 1, 'critical' => 2][$report['state']];
    }
}
