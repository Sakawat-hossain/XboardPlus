<?php

namespace App\Console\Commands;

use App\Services\TrafficReportService;
use Illuminate\Console\Command;

class ResumeTrafficReports extends Command
{
    protected $signature = 'traffic:resume-reports {--prune : Prune old completed receipts beyond retention window}';
    protected $description = 'Resume incomplete traffic report chunks and optionally prune old receipts';

    public function handle(TrafficReportService $service): int
    {
        $resumed = $service->resumeIncompleteChunks(200);
        if ($this->option('prune')) {
            $pruned = $service->pruneCompletedReceipts(14);
            $this->info("Resumed {$resumed} chunks, pruned {$pruned} old receipts.");
        } else {
            $this->info("Resumed {$resumed} chunks.");
        }
        return self::SUCCESS;
    }
}
