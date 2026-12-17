<?php

namespace App\Console\Commands;

use App\Services\NodeSyncService;
use Illuminate\Console\Command;

class RetryNodeSync extends Command
{
    protected $signature = 'node:retry-sync';
    protected $description = 'Retry pending or failed durable node sync deliveries with entitlement recheck';

    public function handle(): int
    {
        $summary = NodeSyncService::deliverPending(limit: 500);
        $this->info("Node sync retries: targeted={$summary['targeted']} published={$summary['published']} failed={$summary['failed']}");
        return self::SUCCESS;
    }
}
