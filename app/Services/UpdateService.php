<?php
namespace App\Services;
use Illuminate\Support\Facades\Cache;

/** Release identity for this distribution. Releases are reviewed and installed manually. */
class UpdateService
{
    public const UPDATE_CHECK_INTERVAL = 86400;
    public const CACHE_LAST_CHECK = 'XBOARDPLUS_LAST_RELEASE_CHECK';

    public function getCurrentVersion(): string { return (string) config('xboardplus.version', '1.0.1'); }

    /**
     * Compute the next semantic version following 1.0.1 .. 1.0.9 -> 1.1.0 progression.
     */
    public static function nextVersion(string $current): string
    {
        $clean = ltrim(trim($current), 'vV');
        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)/', $clean, $m)) {
            throw new \InvalidArgumentException("Invalid semantic version: {$current}");
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];
        $patch = (int) $m[3];

        if ($patch < 9) {
            $patch++;
        } elseif ($minor < 9) {
            $minor++;
            $patch = 0;
        } else {
            $major++;
            $minor = 0;
            $patch = 0;
        }

        return "{$major}.{$minor}.{$patch}";
    }
    public function updateVersionCache(): void { /* Version is explicit release metadata, not a mutable Git cache. */ }
    public function checkForUpdates(): array
    {
        Cache::put(self::CACHE_LAST_CHECK, time(), now()->addDays(30));
        return $this->getCachedUpdateInfo();
    }
    public function getLastCheckTime() { return Cache::get(self::CACHE_LAST_CHECK); }
    public function getCachedUpdateInfo(): array
    {
        return ['has_update' => false, 'is_local_newer' => false, 'current_version' => $this->getCurrentVersion(),
            'latest_version' => $this->getCurrentVersion(), 'update_logs' => [], 'download_url' => '',
            'published_at' => '', 'author' => '', 'release_channel' => 'manual', 'check_available' => false,
            'message' => 'No automatic release feed is configured. Install reviewed XboardPlus releases manually.'];
    }
    public function executeUpdate(): array
    {
        return ['success' => false, 'message' => 'Install reviewed XboardPlus releases manually.'];
    }
}
