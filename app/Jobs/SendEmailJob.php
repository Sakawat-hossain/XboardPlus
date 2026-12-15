<?php

namespace App\Jobs;

use App\Services\MailService;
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
    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($params, $queue = 'send_email')
    {
        $this->onQueue($queue);
        $this->params = $params;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $mailLog = MailService::sendEmail($this->params);
        if (!empty($mailLog['error'])) {
            $delay = self::resolveRetryDelay(
                is_string($mailLog['error']) ? $mailLog['error'] : null,
                (string) ($this->params['template_name'] ?? ''),
                max(1, (int) $this->attempts())
            );
            if ($delay === null) {
                return;
            }
            $this->release($delay);
        }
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

        // Rate-limit responses get long backoff unless this is an interactive auth email.
        if (
            str_contains($normalized, '554 5.7.1')
            || str_contains($normalized, 'too many messages')
            || str_contains($normalized, 'rate')
        ) {
            $delay = 1200 * max(1, $attempts);
            return $isInteractive ? min(30, $delay) : $delay;
        }

        // Transient SMTP errors (421/450/451/452/timeouts) and fallback retry.
        $delay = 20 * max(1, $attempts);
        return $isInteractive ? min(30, $delay) : $delay;
    }
}
