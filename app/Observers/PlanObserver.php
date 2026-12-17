<?php

namespace App\Observers;

use App\Models\Plan;
use App\Models\User;
use App\Services\TrafficResetService;

class PlanObserver
{
    /**
     * reset user  next_reset_at
     */
    public function updated(Plan $plan): void
    {
        if (!$plan->isDirty('reset_traffic_method')) {
            return;
        }
        $trafficResetService = app(TrafficResetService::class);
        User::where('plan_id', $plan->id)
            ->with('plan')
            ->lazyById(500)
            ->each(function (User $user) use ($trafficResetService) {
                User::withoutEvents(function () use ($user, $trafficResetService) {
                    $nextResetTime = $trafficResetService->calculateNextResetTime($user);
                    $user->next_reset_at = $nextResetTime?->timestamp;
                    $user->save();
                });
            });
    }
}

