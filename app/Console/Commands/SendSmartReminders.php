<?php

namespace App\Console\Commands;

use App\Services\SmartReminderService;
use Illuminate\Console\Command;

class SendSmartReminders extends Command
{
    protected $signature = 'send:smartReminders {--dry-run : Preview candidates without creating logs or sending email}';
    protected $description = 'Evaluate and queue Smart Reminder notifications safely';

    public function handle(SmartReminderService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (!$dryRun && !(bool) admin_setting('smart_reminder_enable', false)) {
            $this->info('Smart Reminders disabled.');
            return self::SUCCESS;
        }

        $stats = $service->dispatchBatch($dryRun);
        $this->info("Smart Reminders: queued={$stats['queued']} skipped={$stats['skipped']} deferred={$stats['deferred']} budget={$stats['budget']}");
        return self::SUCCESS;
    }
}
