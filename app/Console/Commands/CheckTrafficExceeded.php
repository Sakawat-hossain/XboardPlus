<?php

namespace App\Console\Commands;

use App\Models\PendingQuotaCheck;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class CheckTrafficExceeded extends Command
{
    protected $signature = 'check:traffic-exceeded';
    protected $description = '检查流量超标用户并通知节点';

    public function handle(): int
    {
        $redisMembers = [];
        try {
            $redisMembers = array_values(array_filter(array_map('intval', (array) Redis::smembers('traffic:pending_check'))));
            foreach ($redisMembers as $uid) {
                if ($uid > 0 && !PendingQuotaCheck::where('user_id', $uid)->exists()) {
                    PendingQuotaCheck::create([
                        'user_id' => $uid,
                        'created_at' => now()->timestamp,
                        'updated_at' => now()->timestamp,
                    ]);
                }
            }
            if (!empty($redisMembers)) {
                Redis::srem('traffic:pending_check', ...$redisMembers);
            }
        } catch (\Throwable) {
            // Redis unavailable; durable v2_pending_quota_checks rows still remain intact.
        }

        $pendingIds = PendingQuotaCheck::orderBy('id')->limit(2000)->pluck('user_id')->map('intval')->all();
        if (empty($pendingIds)) {
            return self::SUCCESS;
        }

        $exceededUsers = User::toBase()
            ->whereIn('id', $pendingIds)
            ->whereRaw('u + d >= transfer_enable')
            ->where('transfer_enable', '>', 0)
            ->where('banned', 0)
            ->select(['id', 'group_id'])
            ->get();

        $notifiedDeliveries = 0;
        foreach ($exceededUsers as $exceededUser) {
            if ($exceededUser->group_id) {
                $deliveries = NodeSyncService::persistUserDeliveries((int) $exceededUser->id, [(int) $exceededUser->group_id], 'remove');
                $res = NodeSyncService::deliverPending((int) $exceededUser->id);
                $notifiedDeliveries += max(count($deliveries), $res['published']);
            }
        }

        PendingQuotaCheck::whereIn('user_id', $pendingIds)->delete();

        $this->info('Checked ' . count($pendingIds) . " users, queued/pushed {$notifiedDeliveries} deliveries for " . $exceededUsers->count() . ' exceeded users.');
        return self::SUCCESS;
    }
}
