<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanupOnlineStatus extends Command
{
    protected $signature = 'cleanup:online-status';

    protected $description = 'Reset stale online_count for users whose devices have expired from Redis';

    public function handle(): void
    {
        $window = max(60, (int) config('xboardplus.online_window_seconds', 300));
        $cutoff = now()->subSeconds($window);
        $affected = 0;

        User::where('online_count', '>', 0)
            ->where(function ($query) use ($cutoff) {
                $query->where('last_online_at', '<', $cutoff)
                    ->orWhereNull('last_online_at');
            })
            ->chunkById(500, function ($users) use ($cutoff, &$affected) {
                DB::transaction(function () use ($users, $cutoff, &$affected) {
                    $ids = $users->pluck('id')->all();
                    $affected += User::whereIn('id', $ids)
                        ->where('online_count', '>', 0)
                        ->where(function ($query) use ($cutoff) {
                            $query->where('last_online_at', '<', $cutoff)
                                ->orWhereNull('last_online_at');
                        })
                        ->lockForUpdate()
                        ->update(['online_count' => 0]);
                });
            });

        if ($affected > 0) {
            $this->info("Reset online_count for {$affected} stale users.");
        }
    }
}
