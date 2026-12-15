<?php

namespace App\Console\Commands;

use App\Models\ServerMachine;
use App\Services\DeviceSync;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

class NodeWatch extends Command
{
    protected $signature = 'node:watch';

    protected $description = 'Monitor active machines and Horizon supervisors with direct short-timeout Telegram alerts';

    public const MACHINE_DOWN_PREFIX = 'nodewatch:machine_down:';
    public const HORIZON_GRACE_KEY = 'nodewatch:horizon_grace_until';
    public const HORIZON_MISSING_KEY = 'nodewatch:horizon_missing';
    public const HORIZON_DOWN_KEY = 'nodewatch:horizon_down';
    private const MACHINE_OFFLINE_THRESHOLD_SECONDS = 180;
    private const HORIZON_MISSING_ALERT_THRESHOLD = 2;

    public static function markHorizonRestartGrace(int $seconds = 120): void
    {
        $until = time() + max(1, $seconds);
        Cache::put(self::HORIZON_GRACE_KEY, $until, max(1, $seconds));
        Cache::forget(self::HORIZON_MISSING_KEY);
        Cache::forget(self::HORIZON_DOWN_KEY);
    }

    public function handle(): int
    {
        $now = time();
        $telegram = app(TelegramService::class);

        $this->checkMachines($now, $telegram);
        $this->checkHorizon($now, $telegram);

        return self::SUCCESS;
    }

    protected function checkMachines(int $now, TelegramService $telegram): void
    {
        $machines = ServerMachine::query()
            ->with(['servers' => fn ($query) => $query->where('enabled', 1)])
            ->get();

        foreach ($machines as $machine) {
            $downKey = self::MACHINE_DOWN_PREFIX . $machine->id;

            // Disabled or empty machines should never stay marked down.
            if (!$machine->is_active || $machine->servers->isEmpty()) {
                Cache::forget($downKey);
                continue;
            }

            $machineRecent = $machine->last_seen_at !== null
                && ($now - (int) $machine->last_seen_at) <= self::MACHINE_OFFLINE_THRESHOLD_SECONDS;
            $anyChildServing = $machine->servers->contains(
                fn ($server) => DeviceSync::isServing($server, $now)
            );

            if ($machineRecent || $anyChildServing) {
                if (Cache::pull($downKey)) {
                    $telegram->sendDirectAdminAlert(
                        "Machine #{$machine->id} ({$machine->name}) recovered and is back online.",
                        4
                    );
                }
                continue;
            }

            if (Cache::add($downKey, $now, 86400)) {
                $telegram->sendDirectAdminAlert(
                    "Machine #{$machine->id} ({$machine->name}) is offline.",
                    4
                );
            }
        }
    }

    protected function checkHorizon(int $now, TelegramService $telegram): void
    {
        $graceUntil = (int) Cache::get(self::HORIZON_GRACE_KEY, 0);
        if ($graceUntil > $now) {
            Cache::forget(self::HORIZON_MISSING_KEY);
            Cache::forget(self::HORIZON_DOWN_KEY);
            return;
        }

        $hasRunningMaster = false;
        try {
            $masters = app(MasterSupervisorRepository::class)->all();
            if (is_array($masters) || $masters instanceof \Traversable) {
                foreach ($masters as $master) {
                    if (($master->status ?? null) === 'running') {
                        $hasRunningMaster = true;
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            $hasRunningMaster = false;
        }

        if ($hasRunningMaster) {
            Cache::forget(self::HORIZON_MISSING_KEY);
            if (Cache::pull(self::HORIZON_DOWN_KEY)) {
                $telegram->sendDirectAdminAlert('Horizon queue supervisor recovered.', 4);
            }
            return;
        }

        $missingCount = ((int) Cache::get(self::HORIZON_MISSING_KEY, 0)) + 1;
        Cache::put(self::HORIZON_MISSING_KEY, $missingCount, 600);

        if ($missingCount >= self::HORIZON_MISSING_ALERT_THRESHOLD && Cache::add(self::HORIZON_DOWN_KEY, $now, 86400)) {
            $telegram->sendDirectAdminAlert(
                'HORIZON_MISSING: No running Horizon master supervisor detected.',
                4
            );
        }
    }
}
