<?php

namespace App\Services;

use App\Models\User;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Services\Plugin\HookManager;

/**
 * Service for handling traffic reset.
 */
class TrafficResetService
{
  /**
   * Resolve the global reset method, treating null/empty/invalid settings as monthly.
   */
  public static function resolveSystemResetMethod(): int
  {
    $raw = admin_setting('reset_traffic_method', Plan::RESET_TRAFFIC_MONTHLY);
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
      return Plan::RESET_TRAFFIC_MONTHLY;
    }
    $val = (int) $raw;
    return in_array($val, [
      Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
      Plan::RESET_TRAFFIC_MONTHLY,
      Plan::RESET_TRAFFIC_NEVER,
      Plan::RESET_TRAFFIC_FIRST_DAY_YEAR,
      Plan::RESET_TRAFFIC_YEARLY,
    ], true) ? $val : Plan::RESET_TRAFFIC_MONTHLY;
  }

  /**
   * Resolve effective reset method for a plan, falling back to system default.
   */
  public static function resolveEffectiveResetMethod(?Plan $plan): int
  {
    if (!$plan) {
      return self::resolveSystemResetMethod();
    }
    if ($plan->reset_traffic_method === null || $plan->reset_traffic_method === Plan::RESET_TRAFFIC_FOLLOW_SYSTEM) {
      return self::resolveSystemResetMethod();
    }
    return (int) $plan->reset_traffic_method;
  }

  /**
   * Check if a user's traffic should be reset and perform the reset.
   */
  public function checkAndReset(User $user, string $triggerSource = TrafficResetLog::SOURCE_AUTO): bool
  {
    if (!$user->shouldResetTraffic()) {
      return false;
    }

    return $this->performReset($user, $triggerSource);
  }

  /**
   * Perform the traffic reset for a user.
   */
  public function performReset(
    User $user,
    string $triggerSource = TrafficResetLog::SOURCE_MANUAL,
    array $metadata = [],
    ?callable $lockedEligibilityCheck = null
  ): bool {
    try {
      return DB::transaction(function () use ($user, $triggerSource, $metadata, $lockedEligibilityCheck) {
        $locked = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
        $locked->loadMissing('plan');

        $isScheduledSource = in_array($triggerSource, [
          TrafficResetLog::SOURCE_AUTO,
          TrafficResetLog::SOURCE_CRON,
          TrafficResetLog::SOURCE_USER_ACCESS,
        ], true);

        // Preserve pending plan/expiry updates from order/gift-card transactions, never stale counters.
        $pending = array_diff_key($user->getDirty(), array_flip(['u', 'd', 'reset_count', 'last_reset_at', 'next_reset_at']));
        $user->setRawAttributes($locked->getAttributes(), true);
        $user->forceFill($pending);
        $user->unsetRelations();
        $user->loadMissing('plan');

        if ($isScheduledSource) {
          if (!$user->isActive() || $user->expired_at === null) {
            return false;
          }
          if (self::resolveEffectiveResetMethod($user->plan) === Plan::RESET_TRAFFIC_NEVER) {
            return false;
          }
          $eligible = $lockedEligibilityCheck !== null
            ? (bool) $lockedEligibilityCheck($user)
            : $user->shouldResetTraffic();
          if (!$eligible) {
            return false;
          }
        }

        $oldUpload = $user->u ?? 0;
        $oldDownload = $user->d ?? 0;
        $oldTotal = $oldUpload + $oldDownload;

        $nextResetTime = $this->calculateNextResetTime($user);
        $nowTs = now()->timestamp;

        $user->update([
          'u' => 0,
          'd' => 0,
          'last_reset_at' => $nowTs,
          'reset_count' => $user->reset_count + 1,
          'next_reset_at' => $nextResetTime ? $nextResetTime->timestamp : null,
        ]);

        $this->recordResetLog($user, [
          'reset_type' => $this->getResetTypeFromPlan($user->plan),
          'trigger_source' => $triggerSource,
          'old_upload' => $oldUpload,
          'old_download' => $oldDownload,
          'old_total' => $oldTotal,
          'new_upload' => 0,
          'new_download' => 0,
          'new_total' => 0,
          'metadata' => !empty($metadata) ? $metadata : null,
        ]);

        $this->clearUserCache($user);
        HookManager::call('traffic.reset.after', $user);
        return true;
      });
    } catch (\Exception $e) {
      Log::error(__('traffic_reset.reset_failed'), [
        'user_id' => $user->id,
        'email' => $user->email,
        'error' => $e->getMessage(),
        'trigger_source' => $triggerSource,
      ]);

      return false;
    }
  }

  /**
   * Calculate the next traffic reset time for a user.
   */
  public function calculateNextResetTime(User $user): ?Carbon
  {
    $user->loadMissing('plan');
    if (
      !$user->plan
      || $user->expired_at === NULL
      || self::resolveEffectiveResetMethod($user->plan) === Plan::RESET_TRAFFIC_NEVER
    ) {
      return null;
    }

    $resetMethod = self::resolveEffectiveResetMethod($user->plan);
    $now = Carbon::now(config('app.timezone'));

    return match ($resetMethod) {
      Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => $this->getNextMonthFirstDay($now),
      Plan::RESET_TRAFFIC_MONTHLY => $this->getNextMonthlyReset($user, $now),
      Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => $this->getNextYearFirstDay($now),
      Plan::RESET_TRAFFIC_YEARLY => $this->getNextYearlyReset($user, $now),
      default => null,
    };
  }

  /**
   * Recompute next_reset_at for all users whose plan inherits the global reset policy (leaving explicit plan overrides intact).
   */
  public function recalculateInheritedSchedules(): int
  {
    $inheritedPlanIds = Plan::query()
      ->whereNull('reset_traffic_method')
      ->pluck('id')
      ->all();
    if (empty($inheritedPlanIds)) {
      return 0;
    }

    $updated = 0;
    User::whereIn('plan_id', $inheritedPlanIds)
      ->with('plan')
      ->orderBy('id')
      ->chunkById(500, function ($users) use (&$updated) {
        User::withoutEvents(function () use ($users, &$updated) {
          foreach ($users as $user) {
            $next = $this->calculateNextResetTime($user);
            $nextTs = $next?->timestamp;
            if ((int) ($user->next_reset_at ?? -1) !== (int) ($nextTs ?? -1) || ($user->next_reset_at === null) !== ($nextTs === null)) {
              $user->next_reset_at = $nextTs;
              $user->save();
              $updated++;
            }
          }
        });
      });

    return $updated;
  }

  /**
   * Recompute next_reset_at for explicit user IDs (e.g., after bulk updates/unban).
   */
  public function recalculateForUsers(array $userIds): int
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (empty($ids)) {
      return 0;
    }

    $updated = 0;
    User::whereIn('id', $ids)
      ->with('plan')
      ->chunkById(500, function ($users) use (&$updated) {
        User::withoutEvents(function () use ($users, &$updated) {
          foreach ($users as $user) {
            $next = $this->calculateNextResetTime($user);
            $user->next_reset_at = $next?->timestamp;
            $user->save();
            $updated++;
          }
        });
      });

    return $updated;
  }

  /**
   * Get the first day of the next month.
   */
  private function getNextMonthFirstDay(Carbon $from): Carbon
  {
    return $from->copy()->startOfMonth()->addMonth();
  }

  /**
   * Get the next monthly reset time based on the user's expiration date.
   *
   * Logic:
   * 1. If the user has no expiration date, reset on the 1st of each month.
   * 2. If the user has an expiration date, use the day of that date as the monthly reset day.
   * 3. Prioritize the reset day in the current month if it has not passed yet.
   * 4. Handle cases where the day does not exist in a month (e.g., 31st in February).
   */
  private function getNextMonthlyReset(User $user, Carbon $from): Carbon
  {
    $expiredAt = Carbon::createFromTimestamp($user->expired_at, config('app.timezone'));
    $resetDay = $expiredAt->day;
    $resetTime = [$expiredAt->hour, $expiredAt->minute, $expiredAt->second];
    
    $currentMonthTarget = $from->copy()->startOfMonth()->day(min($resetDay, $from->daysInMonth))->setTime(...$resetTime);
    if ($currentMonthTarget->timestamp > $from->timestamp) {
      return $currentMonthTarget;
    }
    
    $nextMonthTarget = $from->copy()->startOfMonth()->addMonths(1)->day($resetDay)->setTime(...$resetTime);
    
    if ($nextMonthTarget->month !== ($from->month % 12) + 1) {
      $tz = config('app.timezone');
      $nextMonth = ($from->month % 12) + 1;
      $nextYear = $from->year + ($from->month === 12 ? 1 : 0);
      $lastDayOfNextMonth = Carbon::create($nextYear, $nextMonth, 1, 0, 0, 0, $tz)->endOfMonth()->day;
      $targetDay = min($resetDay, $lastDayOfNextMonth);
      $nextMonthTarget = Carbon::create($nextYear, $nextMonth, $targetDay, 0, 0, 0, $tz)->setTime(...$resetTime);
    }
    
    return $nextMonthTarget;
  }

  /**
   * Get the first day of the next year.
   */
  private function getNextYearFirstDay(Carbon $from): Carbon
  {
    return $from->copy()->addYear()->startOfYear();
  }

  /**
   * Get the next yearly reset time based on the user's expiration date.
   *
   * Logic:
   * 1. If the user has no expiration date, reset on January 1st of each year.
   * 2. If the user has an expiration date, use the month and day of that date as the yearly reset date.
   * 3. Prioritize the reset date in the current year if it has not passed yet.
   * 4. Handle the case of February 29th in a leap year.
   */
  private function getNextYearlyReset(User $user, Carbon $from): Carbon
  {
    $expiredAt = Carbon::createFromTimestamp($user->expired_at, config('app.timezone'));
    $resetMonth = $expiredAt->month;
    $resetDay = $expiredAt->day;
    $resetTime = [$expiredAt->hour, $expiredAt->minute, $expiredAt->second];

    $currentYearTarget = $from->copy()->startOfYear()->month($resetMonth);
    $currentYearTarget->day(min($resetDay, $currentYearTarget->daysInMonth))->setTime(...$resetTime);
    if ($currentYearTarget->timestamp > $from->timestamp) {
      return $currentYearTarget;
    }
    
    $nextYearTarget = $from->copy()->startOfYear()->addYears(1)->month($resetMonth)->day($resetDay)->setTime(...$resetTime);
    
    if ($nextYearTarget->month !== $resetMonth) {
      $tz = config('app.timezone');
      $nextYear = $from->year + 1;
      $lastDayOfMonth = Carbon::create($nextYear, $resetMonth, 1, 0, 0, 0, $tz)->endOfMonth()->day;
      $targetDay = min($resetDay, $lastDayOfMonth);
      $nextYearTarget = Carbon::create($nextYear, $resetMonth, $targetDay, 0, 0, 0, $tz)->setTime(...$resetTime);
    }
    
    return $nextYearTarget;
  }


  /**
   * Record the traffic reset log.
   */
  private function recordResetLog(User $user, array $data): void
  {
    TrafficResetLog::create([
      'user_id' => $user->id,
      'reset_type' => $data['reset_type'],
      'reset_time' => now(),
      'old_upload' => $data['old_upload'],
      'old_download' => $data['old_download'],
      'old_total' => $data['old_total'],
      'new_upload' => $data['new_upload'],
      'new_download' => $data['new_download'],
      'new_total' => $data['new_total'],
      'trigger_source' => $data['trigger_source'],
      'metadata' => $data['metadata'] ?? null,
    ]);
  }

  /**
   * Get the reset type from the user's plan.
   */
  private function getResetTypeFromPlan(?Plan $plan): string
  {
    if (!$plan) {
      return TrafficResetLog::TYPE_MANUAL;
    }

    $resetMethod = self::resolveEffectiveResetMethod($plan);

    return match ($resetMethod) {
      Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => TrafficResetLog::TYPE_FIRST_DAY_MONTH,
      Plan::RESET_TRAFFIC_MONTHLY => TrafficResetLog::TYPE_MONTHLY,
      Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => TrafficResetLog::TYPE_FIRST_DAY_YEAR,
      Plan::RESET_TRAFFIC_YEARLY => TrafficResetLog::TYPE_YEARLY,
      Plan::RESET_TRAFFIC_NEVER => TrafficResetLog::TYPE_MANUAL,
      default => TrafficResetLog::TYPE_MANUAL,
    };
  }

  /**
   * Clear user-related cache.
   */
  private function clearUserCache(User $user): void
  {
    $cacheKeys = [
      "user_traffic_{$user->id}",
      "user_reset_status_{$user->id}",
      "user_subscription_{$user->token}",
    ];

    foreach ($cacheKeys as $key) {
      Cache::forget($key);
    }
  }

  /**
   * Batch check and reset users. Processes all eligible users in batches.
   */
  public function batchCheckReset(int $batchSize = 100, ?callable $progressCallback = null): array
  {
    $startTime = microtime(true);
    $totalResetCount = 0;
    $totalProcessedCount = 0;
    $batchNumber = 1;
    $errors = [];
    $lastProcessedId = 0;
    $nowTs = now()->timestamp;

    try {
      do {
        $users = User::where('next_reset_at', '<=', $nowTs)
          ->whereNotNull('next_reset_at')
          ->where('id', '>', $lastProcessedId)
          ->where(function ($query) use ($nowTs) {
            $query->where('expired_at', '>', $nowTs)
              ->orWhereNull('expired_at');
          })
          ->where('banned', 0)
          ->whereNotNull('plan_id')
          ->orderBy('id')
          ->limit($batchSize)
          ->get();

        if ($users->isEmpty()) {
          break;
        }

        $batchResetCount = 0;

        if ($progressCallback) {
          $progressCallback([
            'batch_number' => $batchNumber,
            'batch_size' => $users->count(),
            'total_processed' => $totalProcessedCount,
          ]);
        }

        foreach ($users as $user) {
          try {
            if ($this->checkAndReset($user, TrafficResetLog::SOURCE_CRON)) {
              $batchResetCount++;
              $totalResetCount++;
            }
            $totalProcessedCount++;
            $lastProcessedId = $user->id;
          } catch (\Exception $e) {
            $error = [
              'user_id' => $user->id,
              'email' => $user->email,
              'error' => $e->getMessage(),
              'batch' => $batchNumber,
              'timestamp' => now()->toDateTimeString(),
            ];
            $batchErrors[] = $error;
            $errors[] = $error;

            Log::error('User traffic reset failed', $error);

            $totalProcessedCount++;
            $lastProcessedId = $user->id;
          }
        }

        $batchNumber++;

        if ($batchNumber % 10 === 0) {
          gc_collect_cycles();
        }

        if ($batchNumber % 5 === 0) {
          usleep(100000);
        }

      } while (true);

    } catch (\Exception $e) {
      Log::error('Batch traffic reset task failed with an exception', [
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
        'total_processed' => $totalProcessedCount,
        'total_reset' => $totalResetCount,
        'last_processed_id' => $lastProcessedId,
      ]);

      $errors[] = [
        'type' => 'system_error',
        'error' => $e->getMessage(),
        'batch' => $batchNumber,
        'last_processed_id' => $lastProcessedId,
        'timestamp' => now()->toDateTimeString(),
      ];
    }

    $totalDuration = round(microtime(true) - $startTime, 2);

    $result = [
      'total_processed' => $totalProcessedCount,
      'total_reset' => $totalResetCount,
      'total_batches' => $batchNumber - 1,
      'error_count' => count($errors),
      'errors' => $errors,
      'duration' => $totalDuration,
      'batch_size' => $batchSize,
      'last_processed_id' => $lastProcessedId,
      'completed_at' => now()->toDateTimeString(),
    ];

    return $result;
  }

  /**
   * Set the initial reset time for a new user.
   */
  public function setInitialResetTime(User $user): void
  {
    if ($user->next_reset_at !== null) {
      return;
    }

    $nextResetTime = $this->calculateNextResetTime($user);

    if ($nextResetTime) {
      $user->update(['next_reset_at' => $nextResetTime->timestamp]);
    }
  }

  /**
   * Get the user's traffic reset history.
   */
  public function getUserResetHistory(User $user, int $limit = 10): \Illuminate\Database\Eloquent\Collection
  {
    return $user->trafficResetLogs()
      ->orderBy('reset_time', 'desc')
      ->limit($limit)
      ->get();
  }

  /**
   * Check if the user is eligible for traffic reset.
   */
  public function canReset(User $user): bool
  {
    return $user->isActive() && $user->plan !== null;
  }

  /**
   * Manually reset a user's traffic (Admin function).
   */
  public function manualReset(User $user, array $metadata = []): bool
  {
    if (!$this->canReset($user)) {
      return false;
    }

    return $this->performReset($user, TrafficResetLog::SOURCE_MANUAL, $metadata);
  }

  /**
   * Safety sweep for users whose monthly reset was missed or lacked next_reset_at.
   */
  public function resetOverdueMonthlyUsers(): array
  {
    $startTime = microtime(true);
    $nowTs = now()->timestamp;
    $tz = config('app.timezone');
    $now = Carbon::createFromTimestamp($nowTs, $tz);
    $systemMethod = self::resolveSystemResetMethod();

    $processed = 0;
    $resetCount = 0;
    $errorCount = 0;

    User::query()
      ->whereNotNull('plan_id')
      ->where('banned', 0)
      ->where(function ($query) use ($nowTs) {
        $query->where('expired_at', '>', $nowTs)
          ->orWhereNull('expired_at');
      })
      ->with('plan')
      ->orderBy('id')
      ->chunkById(500, function ($users) use ($nowTs, $now, $tz, $systemMethod, &$processed, &$resetCount, &$errorCount) {
        foreach ($users as $user) {
          $processed++;
          try {
            if (!$user->plan || $user->expired_at === null) {
              continue;
            }
            $method = self::resolveEffectiveResetMethod($user->plan);
            if (!in_array($method, [Plan::RESET_TRAFFIC_FIRST_DAY_MONTH, Plan::RESET_TRAFFIC_MONTHLY], true)) {
              continue;
            }

            $isDue = function (User $candidate) use ($nowTs, $now, $tz): bool {
              if (!$candidate->plan || $candidate->expired_at === null) {
                return false;
              }
              $candMethod = self::resolveEffectiveResetMethod($candidate->plan);
              if (!in_array($candMethod, [Plan::RESET_TRAFFIC_FIRST_DAY_MONTH, Plan::RESET_TRAFFIC_MONTHLY], true)) {
                return false;
              }
              $dueBySchedule = $candidate->next_reset_at !== null && (int) $candidate->next_reset_at <= $nowTs;
              if ($dueBySchedule) {
                return true;
              }
              $baselineTs = $this->resolveLastResetTimestamp($candidate);
              $baseline = Carbon::createFromTimestamp($baselineTs, $tz);
              return match ($candMethod) {
                Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => $baseline->lt($now->copy()->startOfMonth()),
                Plan::RESET_TRAFFIC_MONTHLY => $baseline->copy()->addMonthNoOverflow()->timestamp <= $nowTs,
                default => false,
              };
            };

            if ($isDue($user)) {
              if ($this->performReset($user, TrafficResetLog::SOURCE_CRON, [], $isDue)) {
                $resetCount++;
              }
            } elseif ($user->next_reset_at === null) {
              $this->setInitialResetTime($user);
            }
          } catch (\Throwable $e) {
            $errorCount++;
            Log::error('Overdue monthly reset sweep failed for user', [
              'user_id' => $user->id,
              'error' => $e->getMessage(),
            ]);
          }
        }
      });

    return [
      'total_processed' => $processed,
      'total_reset' => $resetCount,
      'error_count' => $errorCount,
      'duration' => round(microtime(true) - $startTime, 2),
    ];
  }

  /**
   * Resolve last reset baseline timestamp:
   * last_reset_at -> traffic_reset_logs -> latest completed order / next_reset_at -> created_at.
   */
  public function resolveLastResetTimestamp(User $user): int
  {
    if (!empty($user->last_reset_at)) {
      return (int) $user->last_reset_at;
    }

    $logTime = TrafficResetLog::query()
      ->where('user_id', $user->id)
      ->orderByDesc('reset_time')
      ->value('reset_time');
    if ($logTime !== null) {
      return $logTime instanceof Carbon ? $logTime->timestamp : Carbon::parse($logTime)->timestamp;
    }

    $latestOrder = \App\Models\Order::query()
      ->where('user_id', $user->id)
      ->where('status', \App\Models\Order::STATUS_COMPLETED)
      ->orderByDesc('id')
      ->first(['paid_at', 'updated_at', 'created_at']);
    if ($latestOrder) {
      $orderTs = (int) ($latestOrder->paid_at ?: $latestOrder->updated_at ?: $latestOrder->created_at ?: 0);
      if ($orderTs > 0) {
        return $orderTs;
      }
    }

    if (!empty($user->next_reset_at)) {
      return Carbon::createFromTimestamp((int) $user->next_reset_at, config('app.timezone'))
        ->subMonthNoOverflow()
        ->timestamp;
    }

    return (int) ($user->created_at ?: now()->timestamp);
  }
}