<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class DeviceStateService
{
    private const PREFIX = 'user_devices:';
    private const NODE_SET_PREFIX = 'node_users:';
    public const TTL = 120;                     // device state ttl (supports CGNAT IP rotation)
    private const DB_THROTTLE = 10;             // update db throttle

    /**
     * 批量设置设备
     * 用于 HTTP /alive 和 WebSocket report.devices
     */
    public function setDevices(int $userId, int $nodeId, array $ips): void
    {
        $key = self::PREFIX . $userId;
        $nodeSetKey = self::NODE_SET_PREFIX . $nodeId;
        $timestamp = time();

        $this->removeNodeDevices($nodeId, $userId);

        // Normalize: strip port suffix and deduplicate
        $ips = array_values(array_unique(array_map([self::class, 'normalizeIP'], $ips)));

        if (!empty($ips)) {
            $fields = [];
            foreach ($ips as $ip) {
                $fields["{$nodeId}:{$ip}"] = $timestamp;
            }
            Redis::hMset($key, $fields);
            Redis::expire($key, self::TTL);
            Redis::sadd($nodeSetKey, (string) $userId);
            Redis::expire($nodeSetKey, self::TTL * 2);
        }

        $this->notifyUpdate($userId);
    }

    /**
     * 获取某节点的所有设备数据
     * 返回: {userId: [ip1, ip2, ...], ...}
     */
    public function getNodeDevices(int $nodeId): array
    {
        $nodeSetKey = self::NODE_SET_PREFIX . $nodeId;
        $userIds = Redis::smembers($nodeSetKey);
        if (empty($userIds)) {
            return [];
        }

        $validUids = [];
        $staleMembers = [];
        foreach ($userIds as $uidRaw) {
            $uid = (int) $uidRaw;
            if ($uid <= 0) {
                $staleMembers[] = (string) $uidRaw;
                continue;
            }
            $validUids[] = $uid;
        }
        foreach ($staleMembers as $member) {
            Redis::srem($nodeSetKey, $member);
        }
        if (empty($validUids)) {
            return [];
        }

        $hashes = Redis::pipeline(function ($pipe) use ($validUids) {
            foreach ($validUids as $uid) {
                $pipe->hgetall(self::PREFIX . $uid);
            }
        });

        $prefix = "{$nodeId}:";
        $now = time();
        $result = [];
        foreach ($validUids as $idx => $uid) {
            $data = $hashes[$idx] ?? [];
            $matched = false;
            if (is_array($data)) {
                foreach ($data as $field => $timestamp) {
                    if (str_starts_with((string) $field, $prefix) && ($now - (int) $timestamp <= self::TTL)) {
                        $result[$uid][] = substr((string) $field, strlen($prefix));
                        $matched = true;
                    }
                }
            }
            if (!$matched) {
                Redis::srem($nodeSetKey, (string) $uid);
            }
        }

        return $result;
    }

    /**
     * 删除某节点某用户的设备
     */
    public function removeNodeDevices(int $nodeId, int $userId): void
    {
        $key = self::PREFIX . $userId;
        $prefix = "{$nodeId}:";

        foreach (Redis::hkeys($key) as $field) {
            if (str_starts_with($field, $prefix)) {
                Redis::hdel($key, $field);
            }
        }
        Redis::srem(self::NODE_SET_PREFIX . $nodeId, (string) $userId);
    }

    /**
     * 清除节点所有设备数据（用于节点断开连接）
     */
    public function clearAllNodeDevices(int $nodeId): array
    {
        $oldDevices = $this->getNodeDevices($nodeId);
        $prefix = "{$nodeId}:";

        foreach ($oldDevices as $userId => $ips) {
            $key = self::PREFIX . $userId;
            foreach (Redis::hkeys($key) as $field) {
                if (str_starts_with($field, $prefix)) {
                    Redis::hdel($key, $field);
                }
            }
            $this->notifyUpdate($userId);
        }
        Redis::del(self::NODE_SET_PREFIX . $nodeId);

        return array_keys($oldDevices);
    }

    /**
     * get user device count (deduplicated by IP, filter expired data)
     */
    public function getDeviceCount(int $userId): int
    {
        $data = Redis::hgetall(self::PREFIX . $userId);
        $now = time();
        $ips = [];

        foreach ($data as $field => $timestamp) {
            if ($now - $timestamp <= self::TTL) {
                $ips[] = substr($field, strpos($field, ':') + 1);
            }
        }

        return count(array_unique($ips));
    }

    /**
     * get user device count (for alivelist interface)
     */
    public function getAliveList(Collection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $userIds = $users->pluck('id')->map(fn($id) => (int) $id)->filter(fn($id) => $id > 0)->values()->all();
        if (empty($userIds)) {
            return [];
        }

        $devicesByUser = $this->getUsersDevices($userIds);
        $result = [];
        foreach ($devicesByUser as $userId => $ips) {
            $count = count($ips);
            if ($count > 0) {
                $result[$userId] = $count;
            }
        }

        return $result;
    }

    /**
     * get devices of multiple users (for sync.devices, filter expired data)
     */
    public function getUsersDevices(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn(int $id) => $id > 0)));
        if (empty($userIds)) {
            return [];
        }

        $hashes = Redis::pipeline(function ($pipe) use ($userIds) {
            foreach ($userIds as $userId) {
                $pipe->hgetall(self::PREFIX . $userId);
            }
        });

        $result = [];
        $now = time();
        foreach ($userIds as $idx => $userId) {
            $data = $hashes[$idx] ?? [];
            if (!is_array($data) || empty($data)) {
                continue;
            }
            $ips = [];
            foreach ($data as $field => $timestamp) {
                if ($now - (int) $timestamp <= self::TTL) {
                    $pos = strpos((string) $field, ':');
                    $ips[] = $pos === false ? (string) $field : substr((string) $field, $pos + 1);
                }
            }
            $uniqueIps = array_values(array_unique($ips));
            if (!empty($uniqueIps)) {
                $result[$userId] = $uniqueIps;
            }
        }

        return $result;
    }

    /**
     * Strip known legacy SNAT relay IPs from Redis device hashes for given users.
     */
    public function stripRelayIps(array $relayIps, array $userIds): int
    {
        $normalizedRelay = [];
        foreach ($relayIps as $ip) {
            $clean = self::normalizeIP((string) $ip);
            if ($clean !== '') {
                $normalizedRelay[$clean] = true;
            }
        }
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn(int $id) => $id > 0)));
        if (empty($normalizedRelay) || empty($userIds)) {
            return 0;
        }

        $hashes = Redis::pipeline(function ($pipe) use ($userIds) {
            foreach ($userIds as $userId) {
                $pipe->hgetall(self::PREFIX . $userId);
            }
        });

        $toDelete = [];
        $removed = 0;
        foreach ($userIds as $idx => $userId) {
            $data = $hashes[$idx] ?? [];
            if (!is_array($data) || empty($data)) {
                continue;
            }
            $fields = [];
            foreach (array_keys($data) as $field) {
                $fieldStr = (string) $field;
                $pos = strpos($fieldStr, ':');
                $ipPart = self::normalizeIP($pos === false ? $fieldStr : substr($fieldStr, $pos + 1));
                if (isset($normalizedRelay[$ipPart])) {
                    $fields[] = $fieldStr;
                    $removed++;
                }
            }
            if (!empty($fields)) {
                $toDelete[self::PREFIX . $userId] = $fields;
            }
        }

        if (!empty($toDelete)) {
            Redis::pipeline(function ($pipe) use ($toDelete) {
                foreach ($toDelete as $key => $fields) {
                    $pipe->hdel($key, ...$fields);
                }
            });
        }

        return $removed;
    }

    /**
     * Strip port from IP address: "1.2.3.4:12345" → "1.2.3.4", "[::1]:443" → "::1"
     */
    private static function normalizeIP(string $ip): string
    {
        // [IPv6]:port
        if (preg_match('/^\[(.+)\]:\d+$/', $ip, $m)) {
            return $m[1];
        }
        // IPv4:port
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m)) {
            return $m[1];
        }
        return $ip;
    }

    /**
     * notify update (throttle control)
     */
    public function notifyUpdate(int $userId): void
    {
        $dbThrottleKey = "device:db_throttle:{$userId}";

        if (Cache::add($dbThrottleKey, 1, self::DB_THROTTLE)) {
            User::query()
                ->whereKey($userId)
                ->update([
                    'online_count' => $this->getDeviceCount($userId),
                    'last_online_at' => now(),
                ]);
        }
    }
}
