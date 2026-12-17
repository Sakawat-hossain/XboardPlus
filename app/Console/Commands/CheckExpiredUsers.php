<?php

namespace App\Console\Commands;

use App\Models\NodeSyncDelivery;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;

class CheckExpiredUsers extends Command
{
    protected $signature = 'check:expired-users';
    protected $description = 'Enqueue and deliver node removals for newly expired subscriptions';

    public function handle(): int
    {
        $now = now()->timestamp;
        $queued = 0;

        User::query()
            ->whereNotNull('expired_at')
            ->where('expired_at', '<=', $now)
            ->where('banned', 0)
            ->whereNotNull('group_id')
            ->chunkById(200, function ($users) use (&$queued) {
                foreach ($users as $user) {
                    $alreadyQueuedAfterExpiry = NodeSyncDelivery::where('user_id', $user->id)
                        ->where('desired_action', 'remove')
                        ->where('created_at', '>=', (int) $user->expired_at)
                        ->exists();
                    if ($alreadyQueuedAfterExpiry) {
                        continue;
                    }
                    $deliveries = NodeSyncService::persistUserDeliveries((int) $user->id, [(int) $user->group_id], 'remove');
                    if (!empty($deliveries)) {
                        NodeSyncService::deliverPending((int) $user->id);
                        $queued += count($deliveries);
                    }
                }
            });

        $this->info("Queued {$queued} expiry removal deliveries.");
        return self::SUCCESS;
    }
}
