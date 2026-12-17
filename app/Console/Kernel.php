<?php

namespace App\Console;

use App\Services\Plugin\PluginManager;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        Cache::put(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null), time());
        // xboardplus statistics
        $schedule->command('xboardplus:statistics')->dailyAt('0:10')->onOneServer();
        // check
        $schedule->command('check:order')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:commission')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:ticket')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:traffic-exceeded')->everyMinute()->onOneServer()->withoutOverlapping(10)->runInBackground();
        $schedule->command('check:expired-users')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('traffic:resume-reports')->everyMinute()->onOneServer()->withoutOverlapping(10);
        $schedule->command('traffic:resume-reports', ['--prune'])->dailyAt('02:30')->onOneServer();
        $schedule->command('node:retry-sync')->everyMinute()->onOneServer()->withoutOverlapping(5);
        // reset
        $schedule->command('reset:traffic')->everyMinute()->onOneServer()->withoutOverlapping(10);
        $schedule->command('reset:traffic', ['--overdue'])->hourly()->onOneServer()->withoutOverlapping(30);
        $schedule->command('reset:log')->daily()->onOneServer();
        $schedule->command('sessions:prune')->dailyAt('03:15')->onOneServer();
        // send
        $schedule->command('send:remindMail', ['--force'])->dailyAt('11:30')->onOneServer();
        $schedule->command('send:smartReminders')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(10);
        // horizon metrics
        $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
        // cleanup stale online_count (GC for Redis TTL expiration)
        $schedule->command('cleanup:online-status')->everyFiveMinutes()->onOneServer();
        // node & horizon watchdog
        $schedule->command('node:watch')->everyMinute()->onOneServer()->withoutOverlapping(3);
        // backup Timing
        // if (env('ENABLE_AUTO_BACKUP_AND_UPDATE', false)) {
        //     $schedule->command('backup:database', ['true'])->daily()->onOneServer();
        // }
        app(PluginManager::class)->registerPluginSchedules($schedule);

    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        try {
            app(PluginManager::class)->initializeEnabledPlugins();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Plugin initialization failed during console boot', [
                'error' => $e->getMessage(),
            ]);
        }
        require base_path('routes/console.php');
    }
}
