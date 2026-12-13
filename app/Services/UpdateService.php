<?php
namespace App\Services;
use Illuminate\Support\Facades\Cache;

/** Release identity for this distribution. Releases are reviewed and installed manually. */
class UpdateService
{
    public const UPDATE_CHECK_INTERVAL = 86400;
    public const CACHE_LAST_CHECK = 'XBOARDPLUS_LAST_RELEASE_CHECK';

    public function getCurrentVersion(): string { return (string) config('xboardplus.version', '0.1.0-dev'); }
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
