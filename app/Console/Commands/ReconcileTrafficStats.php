<?php

namespace App\Console\Commands;

use App\Services\StatisticalService;
use Illuminate\Console\Command;

class ReconcileTrafficStats extends Command
{
    protected $signature = 'traffic:reconcile {--date= : Date string (Y-m-d) in panel timezone to reconcile}';
    protected $description = 'Reconcile daily raw server traffic against rate-adjusted user stats and durable receipts';

    public function handle(StatisticalService $statisticalService): int
    {
        $tz = (string) config('app.timezone', 'UTC');
        $dateOpt = $this->option('date');
        $recordAt = $dateOpt
            ? \Carbon\Carbon::parse((string) $dateOpt, $tz)->startOfDay()->timestamp
            : null;

        $reconciliation = $statisticalService->reconcileDailyTraffic($recordAt);
        $this->info("Reconciled {$reconciliation->record_at}: raw_diff={$reconciliation->diff_raw}, rated_diff={$reconciliation->diff_rated}, flagged=" . ($reconciliation->flagged ? 'yes' : 'no'));
        return self::SUCCESS;
    }
}
