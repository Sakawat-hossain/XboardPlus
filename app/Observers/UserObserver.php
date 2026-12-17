<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\NodeSyncService;
use App\Services\TrafficResetService;
use Illuminate\Support\Facades\Log;

class UserObserver
{
  // Capture original attributes during the event; queue jobs only after commit.

  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
  }

  public function updated(User $user): void
  {
    // updated fires before Eloquent synchronizes the original attributes.
    $syncFields = ['group_id', 'uuid', 'speed_limit', 'device_limit', 'banned', 'expired_at', 'transfer_enable', 'u', 'd', 'plan_id'];
    $needsSync = $user->wasChanged($syncFields);
    $oldGroupId = $user->wasChanged('group_id') ? $user->getOriginal('group_id') : null;

    if ($user->wasChanged(['plan_id', 'expired_at', 'banned'])) {
      $this->recalculateNextResetAt($user);
    }

    if ($needsSync) {
      $groupIds = array_filter([$user->group_id, $oldGroupId]);
      if (!empty($groupIds)) {
        NodeSyncService::persistUserDeliveries((int) $user->id, $groupIds, $user->isAvailable() ? 'add' : 'remove');
        $this->safeDispatchNodeSync($user->id, 'updated', $oldGroupId);
      }
    }
  }

  public function created(User $user): void
  {
    $this->recalculateNextResetAt($user);
    if ($user->group_id) {
      NodeSyncService::persistUserDeliveries((int) $user->id, [$user->group_id], $user->isAvailable() ? 'add' : 'remove');
    }
    $this->safeDispatchNodeSync($user->id, 'created');
  }

  public function deleted(User $user): void
  {
    if ($user->group_id) {
      NodeSyncService::persistUserDeliveries((int) $user->id, [$user->group_id], 'remove');
      $this->safeDispatchNodeSync($user->id, 'deleted', $user->group_id);
    }
  }

  private function safeDispatchNodeSync(int $userId, string $action, ?int $oldGroupId = null): void
  {
    try {
      NodeUserSyncJob::dispatch($userId, $action, $oldGroupId)->afterCommit();
    } catch (\Throwable $e) {
      Log::warning('Failed to enqueue NodeUserSyncJob (durable delivery persisted for retry)', [
        'user_id' => $userId,
        'action' => $action,
        'error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * 根据当前用户状态重新计算 next_reset_at
   */
  private function recalculateNextResetAt(User $user): void
  {
    $user->refresh();
    User::withoutEvents(function () use ($user) {
      $nextResetTime = $this->trafficResetService->calculateNextResetTime($user);
      $user->next_reset_at = $nextResetTime?->timestamp;
      $user->save();
    });
  }
}