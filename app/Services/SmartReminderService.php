<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\MailReminderLog;
use App\Models\Plan;
use App\Models\User;
use App\Support\MailTemplateParser;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

class SmartReminderService
{
    public const RULES = [
        'smartExpire7d' => ['setting' => 'smart_reminder_expire_7d', 'kind' => 'expire'],
        'smartExpire3d' => ['setting' => 'smart_reminder_expire_3d', 'kind' => 'expire'],
        'smartExpire24h' => ['setting' => 'smart_reminder_expire_24h', 'kind' => 'expire'],
        'smartExpired' => ['setting' => 'smart_reminder_expired', 'kind' => 'expire'],
        'smartTraffic80' => ['setting' => 'smart_reminder_traffic_80', 'kind' => 'traffic'],
        'smartTraffic95' => ['setting' => 'smart_reminder_traffic_95', 'kind' => 'traffic'],
        'smartTrafficExhausted' => ['setting' => 'smart_reminder_traffic_exhausted', 'kind' => 'traffic'],
    ];

    /**
     * Compute evenly spaced delay seconds within [0, $windowSeconds) for a dispatched batch of size $count,
     * keeping overflow deferred rather than clamped onto the last time slot.
     *
     * @return array<int, int>
     */
    public static function computeEvenSlotDelays(int $count, int $windowSeconds = 3600): array
    {
        if ($count <= 0) {
            return [];
        }
        $windowSeconds = max(60, $windowSeconds);
        $delays = [];
        for ($i = 0; $i < $count; $i++) {
            $delays[] = (int) floor(($i * $windowSeconds) / $count);
        }
        return $delays;
    }

    /**
     * Preview what Smart Reminders would queue without sending mail.
     */
    public function preview(?int $limit = 20): array
    {
        return $this->dispatchBatch(dryRun: true, previewLimit: $limit ?? 20);
    }

    /**
     * Run a Smart Reminders dispatch pass respecting capacity reservation, atomic dedupe, and pacing.
     *
     * @return array{queued: int, skipped: int, delivered: int, failed: int, reserved_auth_slots: int, budget: int, deferred: int, preview: array<int, array<string, mixed>>}
     */
    public function dispatchBatch(bool $dryRun = false, int $previewLimit = 20, ?int $windowSeconds = 3600): array
    {
        $maxPerRun = max(1, (int) admin_setting('smart_reminder_max_per_run', 200));
        $reservedAuth = max(0, (int) admin_setting('smart_reminder_reserved_auth_slots', 20));
        $budget = max(0, $maxPerRun - $reservedAuth);

        $stats = [
            'queued' => 0,
            'skipped' => 0,
            'delivered' => 0,
            'failed' => 0,
            'reserved_auth_slots' => $reservedAuth,
            'budget' => $budget,
            'deferred' => 0,
            'preview' => [],
        ];

        if (!$dryRun && !(bool) admin_setting('smart_reminder_enable', false)) {
            return $stats;
        }

        $nowTs = now()->timestamp;
        $enabledAt = (int) admin_setting('smart_reminder_enabled_at', 0);
        if ($enabledAt <= 0 && !$dryRun) {
            $enabledAt = $nowTs;
            admin_setting(['smart_reminder_enabled_at' => $enabledAt]);
        }

        $candidates = [];
        User::query()
            ->with('plan')
            ->where('banned', 0)
            ->whereNotNull('email')
            ->whereNotNull('plan_id')
            ->orderBy('id')
            ->chunkById(500, function ($users) use (&$candidates, &$stats, $nowTs, $enabledAt) {
                foreach ($users as $user) {
                    foreach (array_keys(self::RULES) as $rule) {
                        $reason = $this->ineligibilityReason($user, $rule, $nowTs, $enabledAt, checkGlobalToggle: false);
                        if ($reason !== null) {
                            continue;
                        }
                        $cycleKey = $this->buildCycleKey($user, $rule);
                        if (MailReminderLog::where('user_id', $user->id)->where('rule', $rule)->where('cycle_key', $cycleKey)->exists()) {
                            $stats['skipped']++;
                            continue;
                        }
                        $candidates[] = ['user' => $user, 'rule' => $rule, 'cycle_key' => $cycleKey];
                    }
                }
            });

        $toProcess = array_slice($candidates, 0, $budget);
        $stats['deferred'] = max(0, count($candidates) - count($toProcess));
        $delays = self::computeEvenSlotDelays(count($toProcess), $windowSeconds ?? 3600);

        foreach ($toProcess as $idx => $entry) {
            /** @var User $user */
            $user = $entry['user'];
            $rule = $entry['rule'];
            $cycleKey = $entry['cycle_key'];
            $delaySeconds = $delays[$idx] ?? 0;

            $vars = $this->buildTemplateVars($user, $rule, $nowTs);
            $subject = $this->buildSubject($rule, $vars);

            if ($dryRun) {
                if (count($stats['preview']) < $previewLimit) {
                    $stats['preview'][] = [
                        'user_id' => $user->id,
                        'email' => $user->email,
                        'rule' => $rule,
                        'cycle_key' => $cycleKey,
                        'delay_seconds' => $delaySeconds,
                        'subject' => MailTemplateParser::render($subject, $vars, false),
                        'vars' => $vars,
                    ];
                }
                $stats['queued']++;
                continue;
            }

            $scheduledFor = $nowTs + $delaySeconds;
            try {
                $log = MailReminderLog::create([
                    'user_id' => $user->id,
                    'rule' => $rule,
                    'cycle_key' => $cycleKey,
                    'email' => $user->email,
                    'status' => MailReminderLog::STATUS_QUEUED,
                    'scheduled_for' => $scheduledFor,
                    'created_at' => $nowTs,
                    'updated_at' => $nowTs,
                ]);
            } catch (QueryException) {
                $stats['skipped']++;
                continue;
            }

            $job = new SendEmailJob([
                'email' => $user->email,
                'subject' => $subject,
                'template_name' => $rule,
                'template_value' => $vars,
                'reminder_log_id' => $log->id,
                'reminder_user_id' => $user->id,
                'reminder_rule' => $rule,
                'reminder_cycle_key' => $cycleKey,
            ], 'send_email_remind');

            if ($delaySeconds > 0) {
                $job->delay($delaySeconds);
            }
            dispatch($job);
            $stats['queued']++;
        }

        return $stats;
    }

    /**
     * Validate immediately before sending a queued reminder that it is still warranted.
     * Returns null when eligible, or a machine-readable skip reason string.
     */
    public function ineligibilityReason(?User $user, string $rule, ?int $nowTs = null, ?int $enabledAt = null, bool $checkGlobalToggle = true): ?string
    {
        if (!$user) {
            return 'user_missing';
        }
        if ((bool) $user->banned) {
            return 'user_banned';
        }
        if (!is_string($user->email) || trim($user->email) === '' || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid_email';
        }

        $meta = self::RULES[$rule] ?? null;
        if (!$meta) {
            return 'unknown_rule';
        }

        if ($checkGlobalToggle && !(bool) admin_setting('smart_reminder_enable', false)) {
            return 'smart_reminder_disabled';
        }
        if (!(bool) admin_setting($meta['setting'], false)) {
            return 'rule_disabled';
        }

        if ($meta['kind'] === 'expire' && !(bool) $user->remind_expire) {
            return 'user_opted_out_expire';
        }
        if ($meta['kind'] === 'traffic' && !(bool) $user->remind_traffic) {
            return 'user_opted_out_traffic';
        }

        $nowTs ??= now()->timestamp;
        $enabledAt ??= (int) admin_setting('smart_reminder_enabled_at', 0);

        if ($meta['kind'] === 'expire') {
            if ($user->expired_at === null) {
                return 'permanent_subscription';
            }
            $remaining = (int) $user->expired_at - $nowTs;
            return match ($rule) {
                'smartExpire7d' => ($remaining > 3 * 86400 && $remaining <= 7 * 86400) ? null : 'outside_7d_window',
                'smartExpire3d' => ($remaining > 86400 && $remaining <= 3 * 86400) ? null : 'outside_3d_window',
                'smartExpire24h' => ($remaining > 0 && $remaining <= 86400) ? null : 'outside_24h_window',
                'smartExpired' => $this->checkExpiredRuleEligibility((int) $user->expired_at, $nowTs, $enabledAt),
                default => 'unknown_rule',
            };
        }

        // Traffic rules require an active non-expired subscription with positive quota.
        if ((int) $user->transfer_enable <= 0) {
            return 'unlimited_or_zero_quota';
        }
        if ($user->expired_at !== null && (int) $user->expired_at <= $nowTs) {
            return 'subscription_already_expired';
        }

        $used = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $ratio = $used / (int) $user->transfer_enable;

        return match ($rule) {
            'smartTraffic80' => ($ratio >= 0.80 && $ratio < 0.95) ? null : 'outside_80_band',
            'smartTraffic95' => ($ratio >= 0.95 && $ratio < 1.00) ? null : 'outside_95_band',
            'smartTrafficExhausted' => $this->checkExhaustedEligibility($user, $ratio, $nowTs, $enabledAt),
            default => 'unknown_rule',
        };
    }

    protected function checkExpiredRuleEligibility(int $expiredAt, int $nowTs, int $enabledAt): ?string
    {
        if ($expiredAt > $nowTs) {
            return 'not_expired_yet';
        }
        if ($enabledAt > 0 && $expiredAt < $enabledAt) {
            return 'expired_before_feature_enabled';
        }
        if (($nowTs - $expiredAt) > 7 * 86400) {
            return 'expired_window_elapsed';
        }
        return null;
    }

    protected function checkExhaustedEligibility(User $user, float $ratio, int $nowTs, int $enabledAt): ?string
    {
        if ($ratio < 1.0) {
            return 'not_exhausted';
        }
        if ($enabledAt > 0) {
            $activityTs = max((int) ($user->t ?? 0), (int) ($user->created_at ?? 0));
            if ($activityTs > 0 && $activityTs < $enabledAt && ($nowTs - $activityTs) > 7 * 86400) {
                return 'exhausted_before_feature_enabled';
            }
        }
        return null;
    }

    public function buildCycleKey(User $user, string $rule): string
    {
        $kind = self::RULES[$rule]['kind'] ?? 'other';
        if ($kind === 'expire') {
            return 'exp:' . (int) ($user->expired_at ?? 0);
        }
        return 'rst:' . (int) ($user->reset_count ?? 0) . ':' . (int) ($user->last_reset_at ?? 0);
    }

    public function buildTemplateVars(User $user, string $rule, ?int $nowTs = null): array
    {
        $nowTs ??= now()->timestamp;
        $tz = (string) config('app.timezone', 'UTC');
        $appName = (string) admin_setting('app_name', 'XboardPlus');
        $appUrl = rtrim((string) admin_setting('app_url', 'https://example.com'), '/');
        $plan = $user->plan;

        $expiredAtFormatted = $user->expired_at !== null
            ? Carbon::createFromTimestamp((int) $user->expired_at, $tz)->format('Y-m-d H:i')
            : '长期有效';
        $remainingDays = $user->expired_at !== null
            ? (string) max(0, (int) ceil(((int) $user->expired_at - $nowTs) / 86400))
            : '0';

        $usedBytes = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $totalBytes = (int) ($user->transfer_enable ?? 0);
        $usagePct = $totalBytes > 0 ? min(100, round(($usedBytes / $totalBytes) * 100, 1)) . '%' : '0%';

        $nextResetFormatted = '';
        if (
            $user->next_reset_at !== null
            && $user->expired_at !== null
            && TrafficResetService::resolveEffectiveResetMethod($plan) !== Plan::RESET_TRAFFIC_NEVER
        ) {
            $nextResetFormatted = Carbon::createFromTimestamp((int) $user->next_reset_at, $tz)->format('Y-m-d H:i');
        }

        $renewalInfo = $this->resolveRenewalOptions($user, $plan);

        return [
            'name' => $appName,
            'url' => $appUrl,
            'plan_name' => $plan?->name ?? '当前订阅',
            'expired_at' => $expiredAtFormatted,
            'remaining_days' => $remainingDays,
            'usage_percent' => $usagePct,
            'used_traffic' => $this->formatBytes($usedBytes),
            'total_traffic' => $this->formatBytes($totalBytes),
            'next_reset_at' => $nextResetFormatted,
            'renewal_url' => $renewalInfo['renewal_url'],
            'replacement_plan' => $renewalInfo['replacement_plan'],
            'support_url' => $renewalInfo['support_url'],
        ];
    }

    /**
     * Offer renewal on current plan when available; otherwise offer an eligible replacement plan or support link.
     *
     * @return array{can_renew: bool, renewal_url: string, replacement_plan: string, support_url: string}
     */
    public function resolveRenewalOptions(User $user, ?Plan $plan): array
    {
        $appUrl = rtrim((string) admin_setting('app_url', 'https://example.com'), '/');
        $supportUrl = trim((string) admin_setting('smart_reminder_support_url', '')) ?: ($appUrl . '/#/ticket');

        $canRenew = false;
        if ($plan && (bool) $plan->renew) {
            $canRenew = true;
            if ((int) ($plan->capacity_limit ?? 0) > 0 && !(new PlanService($plan))->hasCapacity()) {
                $canRenew = false;
            }
        }

        if ($canRenew) {
            return [
                'can_renew' => true,
                'renewal_url' => $appUrl . '/#/plan/' . $plan->id,
                'replacement_plan' => '',
                'support_url' => '',
            ];
        }

        $replacement = PlanService::getAvailablePlans()
            ->first(function (Plan $candidate) use ($plan) {
                return (!$plan || (int) $candidate->id !== (int) $plan->id)
                    && (new PlanService($candidate))->hasCapacity();
            });

        if ($replacement) {
            return [
                'can_renew' => false,
                'renewal_url' => $appUrl . '/#/plan/' . $replacement->id,
                'replacement_plan' => (string) $replacement->name,
                'support_url' => '',
            ];
        }

        return [
            'can_renew' => false,
            'renewal_url' => $supportUrl,
            'replacement_plan' => '',
            'support_url' => $supportUrl,
        ];
    }

    protected function buildSubject(string $rule, array $vars): string
    {
        $appName = $vars['name'] ?? admin_setting('app_name', 'XboardPlus');
        return match ($rule) {
            'smartExpire7d' => "{$appName} - 您的订阅将在 7 天内到期",
            'smartExpire3d' => "{$appName} - 您的订阅将在 3 天内到期",
            'smartExpire24h' => "{$appName} - 您的订阅将在 24 小时内到期",
            'smartTraffic80' => "{$appName} - 流量使用已达 80%",
            'smartTraffic95' => "{$appName} - 流量使用已达 95%",
            'smartTrafficExhausted' => "{$appName} - 流量已耗尽提醒",
            'smartExpired' => "{$appName} - 您的订阅已过期",
            default => "{$appName} - 服务提醒",
        };
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $pow = min(count($units) - 1, (int) floor(log($bytes, 1024)));
        return round($bytes / (1024 ** $pow), 2) . ' ' . $units[$pow];
    }
}
