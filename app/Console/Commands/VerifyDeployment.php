<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Symfony\Component\Process\Process;

class VerifyDeployment extends Command
{
    protected $signature = 'xboardplus:verify-deployment {--strict : Fail if live background runtime signals (scheduler/horizon/ws) are offline}';
    protected $description = 'Verify release hash, file permissions, secret privacy, and runtime worker PHP versions';

    public function handle(): int
    {
        $report = self::collectChecks();
        foreach ($report['checks'] as $name => $check) {
            $status = $check['ok'] ? 'PASS' : ($check['critical'] ? 'FAIL' : 'WARN');
            $this->line("[{$status}] {$name}: {$check['detail']}");
        }

        if ($report['has_critical_failure']) {
            return self::FAILURE;
        }
        if ($this->option('strict') && $report['has_warning']) {
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    public static function collectChecks(): array
    {
        $checks = [];
        $hasCritical = false;
        $hasWarning = false;

        $phpOk = version_compare(PHP_VERSION, '8.2.35', '>=');
        $checks['php_cli_version'] = [
            'ok' => $phpOk,
            'critical' => true,
            'detail' => PHP_VERSION . ' (requires >= 8.2.35)',
        ];
        if (!$phpOk) {
            $hasCritical = true;
        }

        // Check world-writable files in application code paths.
        $worldWritable = [];
        foreach (['app', 'config', 'database', 'routes', 'resources'] as $dir) {
            $path = base_path($dir);
            if (!is_dir($path)) {
                continue;
            }
            foreach (File::allFiles($path) as $file) {
                $perms = @fileperms($file->getPathname());
                if ($perms !== false && (($perms & 0x0002) !== 0)) {
                    $worldWritable[] = $file->getRelativePathname();
                    if (count($worldWritable) >= 20) {
                        break 2;
                    }
                }
            }
        }
        $checks['code_permissions'] = [
            'ok' => empty($worldWritable),
            'critical' => true,
            'detail' => empty($worldWritable) ? 'No world-writable application files' : ('World-writable: ' . implode(', ', $worldWritable)),
        ];
        if (!empty($worldWritable)) {
            $hasCritical = true;
        }

        // Check .env privacy (Windows skips POSIX 0007 mask check gracefully when emulated).
        $envPath = base_path('.env');
        $envOk = true;
        $envDetail = '.env absent';
        if (file_exists($envPath)) {
            $perms = @fileperms($envPath);
            if (DIRECTORY_SEPARATOR === '/' && $perms !== false && (($perms & 0x0007) !== 0)) {
                $envOk = false;
                $envDetail = sprintf('Insecure .env mode %o (must not allow group/world read/write)', $perms & 0777);
            } else {
                $envDetail = '.env permissions OK';
            }
        }
        $checks['secret_permissions'] = [
            'ok' => $envOk,
            'critical' => true,
            'detail' => $envDetail,
        ];
        if (!$envOk) {
            $hasCritical = true;
        }

        // Release commit hash check.
        $headSha = null;
        $headFile = base_path('.git/HEAD');
        if (file_exists($headFile)) {
            $headContent = trim((string) @file_get_contents($headFile));
            if (str_starts_with($headContent, 'ref: ')) {
                $refPath = base_path('.git/' . trim(substr($headContent, 5)));
                if (file_exists($refPath)) {
                    $headSha = trim((string) @file_get_contents($refPath));
                }
            } elseif ($headContent !== '') {
                $headSha = $headContent;
            }
        }
        $expectedSha = config('xboardplus.expected_release_sha') ?: env('EXPECTED_RELEASE_SHA');
        $hashOk = !$expectedSha || ($headSha && str_starts_with(strtolower($headSha), strtolower((string) $expectedSha)));
        $checks['release_hash'] = [
            'ok' => $hashOk,
            'critical' => (bool) $expectedSha,
            'detail' => $headSha ? ('HEAD=' . substr($headSha, 0, 12)) : 'HEAD unavailable',
        ];
        if (!$hashOk) {
            $hasCritical = true;
        }

        // Worker PHP binary check + runtime heartbeat signals.
        $binaryVersion = self::detectPhpBinaryVersion(PHP_BINARY);
        $workerVersionOk = $binaryVersion === null || version_compare($binaryVersion, '8.2.35', '>=');
        $checks['worker_php_version'] = [
            'ok' => $workerVersionOk,
            'critical' => true,
            'detail' => $binaryVersion ? ($binaryVersion . ' (' . PHP_BINARY . ')') : PHP_VERSION,
        ];
        if (!$workerVersionOk) {
            $hasCritical = true;
        }

        $scheduleLast = (int) Cache::get(\App\Utils\CacheKey::get('SCHEDULE_LAST_CHECK_AT', null), 0);
        $schedOk = $scheduleLast > 0 && (now()->timestamp - $scheduleLast) <= 120;
        $checks['scheduler'] = [
            'ok' => $schedOk,
            'critical' => false,
            'detail' => $schedOk ? 'Active' : 'No recent scheduler heartbeat',
        ];
        if (!$schedOk) {
            $hasWarning = true;
        }

        $wsLast = (int) Cache::get(\App\WebSocket\NodeWorker::HEARTBEAT_CACHE_KEY, 0);
        $wsOk = $wsLast > 0 && (now()->timestamp - $wsLast) <= 60;
        $checks['websocket'] = [
            'ok' => $wsOk,
            'critical' => false,
            'detail' => $wsOk ? 'Active' : 'WebSocket server heartbeat absent',
        ];
        if (!$wsOk) {
            $hasWarning = true;
        }

        $horizonOk = false;
        try {
            $masters = app(MasterSupervisorRepository::class)->all();
            $horizonOk = count($masters) > 0;
        } catch (\Throwable) {
            $horizonOk = false;
        }
        $checks['horizon'] = [
            'ok' => $horizonOk,
            'critical' => false,
            'detail' => $horizonOk ? 'Running' : 'No active Horizon master supervisors',
        ];
        if (!$horizonOk) {
            $hasWarning = true;
        }

        return [
            'checks' => $checks,
            'has_critical_failure' => $hasCritical,
            'has_warning' => $hasWarning,
        ];
    }

    private static function detectPhpBinaryVersion(string $binary): ?string
    {
        if ($binary === '' || !is_file($binary)) {
            return null;
        }
        try {
            $proc = new Process([$binary, '-r', 'echo PHP_VERSION;']);
            $proc->setTimeout(5);
            $proc->run();
            if ($proc->isSuccessful()) {
                return trim($proc->getOutput());
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }
}
