<?php

namespace App\Console\Commands;

use App\Services\DataHealthService;
use Illuminate\Console\Command;

class PruneSessions extends Command
{
    protected $signature = 'sessions:prune {--days= : Retention days threshold (default from settings or 90)} {--dry-run : Report matching sessions without deleting}';
    protected $description = 'Apply configurable session retention policy with dry-run and audit logging';

    public function handle(DataHealthService $service): int
    {
        $daysOpt = $this->option('days');
        $days = $daysOpt !== null ? (int) $daysOpt : null;
        $dryRun = (bool) $this->option('dry-run');

        $result = $service->pruneSessions($days, $dryRun);
        $this->info("Session prune ({$result['retention_days']}d, dry_run=" . ($result['dry_run'] ? 'true' : 'false') . "): matched={$result['matched']} deleted={$result['deleted']}");
        return self::SUCCESS;
    }
}
