<?php

namespace App\Providers;

use App\Models\Plugin;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Octane\Events\WorkerStarting;

class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PluginManager::class, function ($app) {
            return new PluginManager();
        });
    }

    public function boot(): void
    {
        foreach (['plugins', 'plugins-core'] as $dir) {
            $path = base_path($dir);
            if (!file_exists($path)) {
                mkdir($path, 0755, true);
            }
        }

        // Ensure bundled plugins-core/ implementations always take precedence over user plugins/.
        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, 'Plugin\\')) {
                return;
            }
            $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, 7)) . '.php';
            foreach ([base_path('plugins-core'), base_path('plugins')] as $root) {
                $candidate = $root . DIRECTORY_SEPARATOR . $relative;
                if (is_file($candidate)) {
                    require_once $candidate;
                    return;
                }
            }
        }, true, true);
    }
}