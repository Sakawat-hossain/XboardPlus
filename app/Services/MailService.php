<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailReminderLog;
use App\Models\MailTemplate;
use App\Models\User;
use App\Support\MailTemplateParser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MailService
{
    /**
     * Render {{key}} and {{key | fallback}} placeholders via unified parser.
     */
    public static function renderPlaceholders(string $template, array $vars = [], bool $escapeHtml = true, bool $rawContentAllowed = false): string
    {
        return MailTemplateParser::render($template, $vars, $escapeHtml, $rawContentAllowed);
    }

    /**
     * 获取需要发送提醒的用户总数
     */
    public function getTotalUsersNeedRemind(): int
    {
        return User::where(function ($query) {
            $query->where('remind_expire', true)
                ->orWhere('remind_traffic', true);
        })
            ->where('banned', false)
            ->whereNotNull('email')
            ->count();
    }

    /**
     * 分块处理用户提醒邮件（使用 chunkById、原子去重、智能防重叠以及独立 queued/skipped 计数）
     */
    public function processUsersInChunks(int $chunkSize, ?callable $progressCallback = null, ?int $windowSeconds = 3600): array
    {
        $statistics = [
            'processed_users' => 0,
            'expire_emails' => 0,
            'traffic_emails' => 0,
            'queued' => 0,
            'skipped' => 0,
            'delivered' => 0,
            'failed' => 0,
            'errors' => 0,
        ];

        $maxPerRun = max(1, (int) admin_setting('smart_reminder_max_per_run', 500));
        $reservedAuth = max(0, (int) admin_setting('smart_reminder_reserved_auth_slots', 20));
        $budget = max(0, $maxPerRun - $reservedAuth);

        User::select('id', 'email', 'plan_id', 'expired_at', 'transfer_enable', 'u', 'd', 'remind_expire', 'remind_traffic', 'reset_count', 'last_reset_at', 'next_reset_at', 'banned')
            ->with('plan')
            ->where(function ($query) {
                $query->where('remind_expire', true)
                    ->orWhere('remind_traffic', true);
            })
            ->where('banned', false)
            ->whereNotNull('email')
            ->orderBy('id')
            ->chunkById($chunkSize, function ($users) use (&$statistics, $progressCallback, $budget, $windowSeconds) {
                $this->processUserChunk($users, $statistics, $budget, $windowSeconds ?? 3600);

                if ($progressCallback) {
                    $progressCallback();
                }

                if ($statistics['processed_users'] % 2500 === 0) {
                    gc_collect_cycles();
                }
            });

        return $statistics;
    }

    /**
     * 处理用户块
     */
    private function processUserChunk($users, array &$statistics, int $budget = 500, int $windowSeconds = 3600): void
    {
        $smartEnabled = (bool) admin_setting('smart_reminder_enable', false);

        foreach ($users as $user) {
            try {
                $statistics['processed_users']++;
                $dispatchedForUser = 0;

                if ($statistics['queued'] >= $budget) {
                    $statistics['skipped']++;
                    continue;
                }

                // Prevent duplicate overlap when Smart Reminders handles expiration windows.
                $smartExpireHandles = $smartEnabled && (bool) admin_setting('smart_reminder_expire_24h', false);
                if (!$smartExpireHandles && $user->remind_expire && $this->shouldSendExpireRemind($user)) {
                    $delay = $this->computeSlotDelay($statistics['queued'], $budget, $windowSeconds);
                    if ($this->remindExpire($user, $delay)) {
                        $statistics['expire_emails']++;
                        $statistics['queued']++;
                        $dispatchedForUser++;
                    }
                }

                $smartTrafficHandles = $smartEnabled && (bool) admin_setting('smart_reminder_traffic_80', false);
                if (!$smartTrafficHandles && $statistics['queued'] < $budget && $user->remind_traffic && $this->shouldSendTrafficRemind($user)) {
                    $delay = $this->computeSlotDelay($statistics['queued'], $budget, $windowSeconds);
                    if ($this->remindTraffic($user, $delay)) {
                        $statistics['traffic_emails']++;
                        $statistics['queued']++;
                        $dispatchedForUser++;
                    }
                }

                if ($dispatchedForUser === 0) {
                    $statistics['skipped']++;
                }
            } catch (\Exception $e) {
                $statistics['errors']++;
                $statistics['failed']++;

                Log::error('发送提醒邮件失败', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function computeSlotDelay(int $index, int $budget, int $windowSeconds): int
    {
        if ($budget <= 1 || $windowSeconds <= 0) {
            return 0;
        }
        return (int) floor(($index * $windowSeconds) / $budget);
    }

    /**
     * 检查是否应该发送过期提醒（包含精确 24 小时边界）。
     */
    public function shouldSendExpireRemind(User $user): bool
    {
        if ($user->expired_at === null || (bool) $user->banned) {
            return false;
        }
        $now = now()->timestamp;
        $remaining = (int) $user->expired_at - $now;
        return $remaining > 0 && $remaining <= 86400;
    }

    /**
     * 检查是否应该发送流量提醒。
     */
    public function shouldSendTrafficRemind(User $user): bool
    {
        return $this->remindTrafficIsWarnValue($user->u ?? 0, $user->d ?? 0, $user->transfer_enable ?? 0)
            && ($user->expired_at === null || (int) $user->expired_at > now()->timestamp);
    }

    public function remindTraffic(User $user, int $delaySeconds = 0): bool
    {
        if (!$user->remind_traffic || (bool) $user->banned) {
            return false;
        }
        if (!$this->remindTrafficIsWarnValue($user->u ?? 0, $user->d ?? 0, $user->transfer_enable ?? 0)) {
            return false;
        }
        if ((bool) admin_setting('smart_reminder_enable', false) && (bool) admin_setting('smart_reminder_traffic_80', false)) {
            return false;
        }

        $nowTs = now()->timestamp;
        $cycleKey = 'legacy-traffic:' . (int) ($user->reset_count ?? 0) . ':' . (int) ($user->last_reset_at ?? 0);

        try {
            $log = MailReminderLog::create([
                'user_id' => $user->id,
                'rule' => 'remindTraffic',
                'cycle_key' => $cycleKey,
                'email' => $user->email,
                'status' => MailReminderLog::STATUS_QUEUED,
                'scheduled_for' => $nowTs + $delaySeconds,
                'created_at' => $nowTs,
                'updated_at' => $nowTs,
            ]);
        } catch (QueryException) {
            return false;
        }

        $vars = app(SmartReminderService::class)->buildTemplateVars($user, 'smartTraffic80', $nowTs);
        $job = new SendEmailJob([
            'email' => $user->email,
            'subject' => __('The traffic usage in :app_name has reached 80%', [
                'app_name' => admin_setting('app_name', 'XboardPlus'),
            ]),
            'template_name' => 'remindTraffic',
            'template_value' => $vars,
            'reminder_log_id' => $log->id,
            'reminder_user_id' => $user->id,
            'reminder_rule' => 'remindTraffic',
            'reminder_cycle_key' => $cycleKey,
        ], 'send_email_remind');

        if ($delaySeconds > 0) {
            $job->delay($delaySeconds);
        }
        dispatch($job);
        return true;
    }

    public function remindExpire(User $user, int $delaySeconds = 0): bool
    {
        if (!$this->shouldSendExpireRemind($user)) {
            return false;
        }
        if ((bool) admin_setting('smart_reminder_enable', false) && (bool) admin_setting('smart_reminder_expire_24h', false)) {
            return false;
        }

        $nowTs = now()->timestamp;
        $cycleKey = 'legacy-exp:' . (int) $user->expired_at;

        try {
            $log = MailReminderLog::create([
                'user_id' => $user->id,
                'rule' => 'remindExpire',
                'cycle_key' => $cycleKey,
                'email' => $user->email,
                'status' => MailReminderLog::STATUS_QUEUED,
                'scheduled_for' => $nowTs + $delaySeconds,
                'created_at' => $nowTs,
                'updated_at' => $nowTs,
            ]);
        } catch (QueryException) {
            return false;
        }

        $vars = app(SmartReminderService::class)->buildTemplateVars($user, 'smartExpire24h', $nowTs);
        $job = new SendEmailJob([
            'email' => $user->email,
            'subject' => __('The service in :app_name is about to expire', [
                'app_name' => admin_setting('app_name', 'XboardPlus'),
            ]),
            'template_name' => 'remindExpire',
            'template_value' => $vars,
            'reminder_log_id' => $log->id,
            'reminder_user_id' => $user->id,
            'reminder_rule' => 'remindExpire',
            'reminder_cycle_key' => $cycleKey,
        ], 'send_email_remind');

        if ($delaySeconds > 0) {
            $job->delay($delaySeconds);
        }
        dispatch($job);
        return true;
    }

    private function remindTrafficIsWarnValue($u, $d, $transfer_enable)
    {
        $ud = $u + $d;
        if (!$ud)
            return false;
        if (!$transfer_enable)
            return false;
        $percentage = ($ud / $transfer_enable) * 100;
        if ($percentage < 80)
            return false;
        if ($percentage >= 100)
            return false;
        return true;
    }

    public static function sendEmail(array $params)
    {
        if (admin_setting('email_host')) {
            Config::set('mail.host', admin_setting('email_host', config('mail.host')));
            Config::set('mail.port', admin_setting('email_port', config('mail.port')));
            Config::set('mail.encryption', admin_setting('email_encryption', config('mail.encryption')));
            Config::set('mail.username', admin_setting('email_username', config('mail.username')));
            Config::set('mail.password', admin_setting('email_password', config('mail.password')));
            Config::set('mail.from.address', admin_setting('email_from_address', config('mail.from.address')));
            Config::set('mail.from.name', admin_setting('app_name', 'XboardPlus'));
        }
        $email = $params['email'];
        $subject = $params['subject'];
        $templateName = $params['template_name'];

        $templateValue = $params['template_value'] ?? [];
        $vars = is_array($templateValue) ? ($templateValue['vars'] ?? []) : [];
        $contentMode = is_array($templateValue) ? ($templateValue['content_mode'] ?? null) : null;

        if (is_array($vars) && !empty($vars)) {
            $subject = self::renderPlaceholders((string) $subject, $vars, escapeHtml: false);

            if (is_array($templateValue) && isset($templateValue['content']) && is_string($templateValue['content'])) {
                $templateValue['content'] = self::renderPlaceholders($templateValue['content'], $vars, escapeHtml: true, rawContentAllowed: true);
            }
        }

        if ($contentMode === 'text' && is_array($templateValue) && isset($templateValue['content']) && is_string($templateValue['content'])) {
            $templateValue['content'] = e($templateValue['content']);
        }

        $params['template_value'] = $templateValue;

        $cacheKey = "mail_template:{$templateName}";
        $cached = Cache::get($cacheKey);
        if ($cached === null) {
            $dbTemplate = MailTemplate::where('name', $templateName)->first();
            Cache::put($cacheKey, $dbTemplate ?: 'none', 3600);
        } else {
            $dbTemplate = ($cached === 'none') ? null : $cached;
        }

        try {
            if ($dbTemplate) {
                $plainVars = self::buildPlainVars(is_array($templateValue) ? $templateValue : []);
                $safeVars = self::buildSafeVars(is_array($templateValue) ? $templateValue : []);
                $renderedSubject = self::renderPlaceholders($dbTemplate->subject, $plainVars, escapeHtml: false);
                $renderedContent = self::renderPlaceholders($dbTemplate->content, $safeVars, escapeHtml: true, rawContentAllowed: true);
                $subject = $renderedSubject ?: $subject;

                Mail::html($renderedContent, function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                });
                $params['template_name'] = 'db:' . $templateName;
            } else {
                $params['template_name'] = 'mail.default.' . $templateName;
                Mail::send(
                    $params['template_name'],
                    $params['template_value'],
                    function ($message) use ($email, $subject) {
                        $message->to($email)->subject($subject);
                    }
                );
            }
            $error = null;
        } catch (\Exception $e) {
            Log::error($e);
            $error = $e->getMessage();
        }
        $log = [
            'email' => $email,
            'subject' => $subject,
            'template_name' => $params['template_name'],
            'error' => $error,
            'config' => config('mail'),
        ];
        MailLog::create($log);
        return $log;
    }

    private static function buildPlainVars(array $templateValue): array
    {
        $plain = [];
        if (isset($templateValue['vars']) && is_array($templateValue['vars'])) {
            foreach ($templateValue['vars'] as $k => $v) {
                if (is_scalar($v)) {
                    $plain[(string) $k] = (string) $v;
                }
            }
        }
        foreach ($templateValue as $key => $value) {
            if (is_scalar($value)) {
                $plain[(string) $key] = (string) $value;
            }
        }
        return $plain;
    }

    /**
     * Build HTML-escaped vars for DB template rendering.
     */
    private static function buildSafeVars(array $templateValue): array
    {
        $safe = [];
        if (isset($templateValue['vars']) && is_array($templateValue['vars'])) {
            foreach ($templateValue['vars'] as $k => $v) {
                if (is_scalar($v)) {
                    $safe[(string) $k] = e((string) $v);
                }
            }
        }
        foreach ($templateValue as $key => $value) {
            if (is_scalar($value)) {
                $safe[(string) $key] = e((string) $value);
            }
        }
        if (isset($templateValue['content'])) {
            $content = (string) $templateValue['content'];
            $contentMode = $templateValue['content_mode'] ?? null;
            $safe['content'] = ($contentMode === 'text') ? nl2br($content) : $content;
        }
        return $safe;
    }
}
