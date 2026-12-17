<?php

namespace App\Jobs;

use App\Models\MailReminderLog;
use App\Models\User;
use App\Services\MailService;
use App\Services\SmartReminderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $params;

    public $tries = 3;
    public $timeout = 10;

    public function __construct($params, $queue = 'send_email')
    {
        $this->onQueue($queue);
        $this->params = $params;
    }

    public function handle(): void
    {
        $params = $this->params;
        $reminderLogId = isset($params['reminder_log_id']) ? (int) $params['reminder_log_id'] : 0;
        $reminderRule = isset($params['reminder_rule']) ? (string) $params['reminder_rule'] : null;
        $reminderUserId = isset($params['reminder_user_id']) ? (int) $params['reminder_user_id'] : 0;
        $reminderLog = $reminderLogId > 0 ? MailReminderLog::find($reminderLogId) : null;

        if ($reminderRule !== null && $reminderUserId > 0) {
            $user = User::with('plan')->find($reminderUserId);
            $skipReason = $this->evaluateReminderPreSend($user, $reminderRule);
            if ($skipReason !== null) {
                if ($reminderLog) {
                    $reminderLog->forceFill([
                        'status' => MailReminderLog::STATUS_SKIPPED,
                        'skip_reason' => $skipReason,
                    ])->save();
                }
                return;
            }

            // Refresh recipient email, renewal options, and next reset time right before sending.
            $params['email'] = $user->email;
            $smartRuleForVars = match ($reminderRule) {
                'remindExpire' => 'smartExpire24h',
                'remindTraffic' => 'smartTraffic80',
                default => $reminderRule,
            };
            $params['template_value'] = array_merge(
                is_array($params['template_value'] ?? null) ? $params['template_value'] : [],
                app(SmartReminderService::class)->buildTemplateVars($user, $smartRuleForVars)
            );
        }

        $mailLog = MailService::sendEmail($params);
        if (empty($mailLog['error'])) {
            if ($reminderLog) {
                $reminderLog->forceFill([
                    'email' => $params['email'],
                    'status' => MailReminderLog::STATUS_DELIVERED,
                    'sent_at' => now()->timestamp,
                    'error' => null,
                ])->save();
            }
            return;
        }

        $delay = self::resolveRetryDelay(
            is_string($mailLog['error']) ? $mailLog['error'] : null,
            (string) ($params['template_name'] ?? ''),
            max(1, (int) $this->attempts())
        );

        if ($reminderLog && ($delay === null || (int) $this->attempts() >= (int) $this->tries)) {
            $reminderLog->forceFill([
                'status' => MailReminderLog::STATUS_FAILED,
                'error' => substr((string) $mailLog['error'], 0, 500),
            ])->save();
        }

        if ($delay === null) {
            return;
        }
        $this->release($delay);
    }

    protected function evaluateReminderPreSend(?User $user, string $rule): ?string
    {
        if (isset(SmartReminderService::RULES[$rule])) {
            return app(SmartReminderService::class)->ineligibilityReason($user, $rule);
        }

        if (!$user) {
            return 'user_missing';
        }
        if ((bool) $user->banned) {
            return 'user_banned';
        }
        if (!is_string($user->email) || trim($user->email) === '' || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid_email';
        }
        if (!(bool) admin_setting('remind_mail_enable', false)) {
            return 'remind_mail_disabled';
        }

        $mailService = app(MailService::class);
        if ($rule === 'remindExpire') {
            if (!(bool) $user->remind_expire) {
                return 'user_opted_out_expire';
            }
            return $mailService->shouldSendExpireRemind($user) ? null : 'expire_condition_no_longer_met';
        }

        if ($rule === 'remindTraffic') {
            if (!(bool) $user->remind_traffic) {
                return 'user_opted_out_traffic';
            }
            return $mailService->shouldSendTrafficRemind($user) ? null : 'traffic_condition_no_longer_met';
        }

        return null;
    }

    /**
     * Classify an SMTP delivery error into a retry delay in seconds,
     * or null when the failure is a permanent bounce and must not be retried.
     */
    public static function resolveRetryDelay(?string $error, string $templateName = '', int $attempts = 1): ?int
    {
        $normalized = strtolower((string) $error);
        if ($normalized === '') {
            return null;
        }

        // Permanent 550 / 553 bounces must not be retried.
        if (preg_match('/\b(550|553)\b/', $normalized)) {
            return null;
        }

        $isInteractive = in_array($templateName, ['verify', 'mailLogin'], true);

        if (
            str_contains($normalized, '554 5.7.1')
            || str_contains($normalized, 'too many messages')
            || str_contains($normalized, 'rate')
        ) {
            $delay = 1200 * max(1, $attempts);
            return $isInteractive ? min(30, $delay) : $delay;
        }

        $delay = 20 * max(1, $attempts);
        return $isInteractive ? min(30, $delay) : $delay;
    }
}
