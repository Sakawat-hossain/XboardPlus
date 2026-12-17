<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DeviceSync
{
    /**
     * Detect whether a node is a hidden SNAT relay parent (show=0, has enabled child nodes,
     * and does NOT enable accept_proxy_protocol).
     *
     * PROXY Protocol v2 parents (accept_proxy_protocol=true) receive real client IPs and
     * must continue enforcing true per-device limits, so this always returns false for them.
     */
    public static function isHiddenRelayParent(Server $node, ?Collection $allServers = null): bool
    {
        if ((bool) $node->show) {
            return false;
        }

        if ((bool) data_get($node->protocol_settings, 'accept_proxy_protocol', false)) {
            return false;
        }

        if ($allServers !== null) {
            return $allServers->contains(function (Server $candidate) use ($node) {
                return (int) $candidate->parent_id === (int) $node->id
                    && (bool) ($candidate->enabled ?? true);
            });
        }

        return Server::query()
            ->where('parent_id', $node->id)
            ->where('enabled', 1)
            ->exists();
    }

    /**
     * Collect normalized IP literals of enabled child relay nodes whose parent is a legacy SNAT node.
     *
     * @return array<int, string>
     */
    public static function getLegacyRelayIps(?Collection $allServers = null): array
    {
        $servers = $allServers ?? Server::query()->get();
        $serversById = $servers->keyBy('id');

        $hiddenParentIds = [];
        foreach ($servers as $server) {
            if (self::isHiddenRelayParent($server, $servers)) {
                $hiddenParentIds[(int) $server->id] = true;
            }
        }

        if (empty($hiddenParentIds)) {
            return [];
        }

        $ips = [];
        foreach ($servers as $child) {
            $parentId = (int) ($child->parent_id ?? 0);
            if ($parentId <= 0 || !isset($hiddenParentIds[$parentId]) || !(bool) ($child->enabled ?? true)) {
                continue;
            }
            $host = trim((string) $child->host);
            if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $host;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Filter out any known legacy SNAT relay IPs from an IP list.
     *
     * @param array<int, string> $ips
     * @param array<int, string> $legacyRelayIps
     * @return array<int, string>
     */
    public static function filterNonRelayIps(array $ips, array $legacyRelayIps): array
    {
        if (empty($ips) || empty($legacyRelayIps)) {
            return array_values($ips);
        }
        $lookup = array_flip($legacyRelayIps);
        return array_values(array_filter($ips, fn($ip) => !isset($lookup[(string) $ip])));
    }

    /**
     * Determine whether a node is actively serving via WS online status or recent check/push timestamps.
     */
    public static function isServing(Server $node, ?int $now = null): bool
    {
        $now ??= time();
        if (NodeSyncService::isNodeOnline((int) $node->id)) {
            return true;
        }

        $type = strtoupper((string) $node->type);
        $lastCheck = (int) Cache::get(CacheKey::get("SERVER_{$type}_LAST_CHECK_AT", $node->id), 0);
        if ($lastCheck > 0 && ($now - $lastCheck) <= Server::CHECK_INTERVAL) {
            return true;
        }

        $lastPush = (int) Cache::get(CacheKey::get("SERVER_{$type}_LAST_PUSH_AT", $node->id), 0);
        return $lastPush > 0 && ($now - $lastPush) <= Server::CHECK_INTERVAL;
    }

    /**
     * Batch-sync device state to connected nodes and return per-stage delivery counts.
     *
     * @return array{targeted: int, published: int, socket_accepted: int, failed: int, node_confirmed: int, delivery_ids: array<int,int>}
     */
    public static function syncNodesDetailed(array $nodeIds, DeviceStateService $deviceStateService): array
    {
        $summary = [
            'targeted' => 0,
            'published' => 0,
            'socket_accepted' => 0,
            'failed' => 0,
            'node_confirmed' => 0,
            'delivery_ids' => [],
        ];

        $nodeIds = array_values(array_unique(array_filter(array_map('intval', $nodeIds), fn (int $id) => $id > 0)));
        if (empty($nodeIds)) {
            return $summary;
        }

        $allServers = Server::query()->get();
        $serversById = $allServers->keyBy('id');
        $legacyRelayIps = self::getLegacyRelayIps($allServers);

        $targetNodes = [];
        $allGroupIds = [];
        foreach ($nodeIds as $nodeId) {
            /** @var Server|null $node */
            $node = $serversById->get($nodeId);
            if (!$node || !(bool) ($node->enabled ?? true)) {
                continue;
            }
            if (self::isHiddenRelayParent($node, $allServers)) {
                continue;
            }
            if (!self::isServing($node)) {
                continue;
            }
            $groups = array_values(array_unique(array_map('strval', $node->group_ids ?? [])));
            if (empty($groups)) {
                continue;
            }
            $targetNodes[] = ['node' => $node, 'groups' => $groups];
            foreach ($groups as $gid) {
                $allGroupIds[$gid] = true;
            }
        }

        if (empty($targetNodes) || empty($allGroupIds)) {
            return $summary;
        }

        $users = User::toBase()
            ->whereIn('group_id', array_keys($allGroupIds))
            ->whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                    ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->select(['id', 'group_id'])
            ->get();

        $usersByGroup = [];
        $allUserIds = [];
        foreach ($users as $user) {
            $gid = (string) $user->group_id;
            $uid = (int) $user->id;
            $usersByGroup[$gid][] = $uid;
            $allUserIds[$uid] = true;
        }

        if (empty($allUserIds)) {
            return $summary;
        }

        if (!empty($legacyRelayIps)) {
            $deviceStateService->stripRelayIps($legacyRelayIps, array_keys($allUserIds));
        }

        $devicesByUser = $deviceStateService->getUsersDevices(array_keys($allUserIds));
        if (!empty($legacyRelayIps)) {
            foreach ($devicesByUser as $uid => $ips) {
                $filtered = self::filterNonRelayIps($ips, $legacyRelayIps);
                if (empty($filtered)) {
                    unset($devicesByUser[$uid]);
                } else {
                    $devicesByUser[$uid] = $filtered;
                }
            }
        }

        foreach ($targetNodes as $entry) {
            /** @var Server $node */
            $node = $entry['node'];
            $summary['targeted']++;
            $nodeDevices = [];
            foreach ($entry['groups'] as $gid) {
                foreach ($usersByGroup[$gid] ?? [] as $uid) {
                    if (isset($devicesByUser[$uid])) {
                        $nodeDevices[$uid] = $devicesByUser[$uid];
                    }
                }
            }

            $delivery = NodeSyncService::persistNodeDelivery((int) $node->id, 'sync.devices');
            $summary['delivery_ids'][] = $delivery->id;

            if (NodeRegistry::get((int) $node->id) !== null) {
                $summary['published']++;
                $accepted = NodeRegistry::send((int) $node->id, 'sync.devices', [
                    'users' => $nodeDevices,
                    'revision' => $delivery->revision,
                    'delivery_id' => $delivery->id,
                ]);
                if ($accepted) {
                    $delivery->forceFill([
                        'status' => \App\Models\NodeSyncDelivery::STATUS_SOCKET_ACCEPTED,
                        'published_at' => now()->timestamp,
                        'socket_accepted_at' => now()->timestamp,
                    ])->save();
                    $summary['socket_accepted']++;
                    Log::debug("[WS] Pushed device state to node#{$node->id}: " . count($nodeDevices) . ' users');
                } else {
                    $delivery->forceFill([
                        'status' => \App\Models\NodeSyncDelivery::STATUS_FAILED,
                        'attempts' => 1,
                        'next_retry_at' => now()->timestamp + 10,
                        'last_error' => 'WebSocket send rejected',
                    ])->save();
                    $summary['failed']++;
                }
            } else {
                $delivery->forceFill([
                    'status' => \App\Models\NodeSyncDelivery::STATUS_FAILED,
                    'attempts' => 1,
                    'next_retry_at' => now()->timestamp + 10,
                    'last_error' => 'Node socket not connected in registry',
                ])->save();
                $summary['failed']++;
            }
        }

        if (!empty($summary['delivery_ids'])) {
            $summary['node_confirmed'] = \App\Models\NodeSyncDelivery::whereIn('id', $summary['delivery_ids'])
                ->where('status', \App\Models\NodeSyncDelivery::STATUS_CONFIRMED)
                ->count();
        }

        return $summary;
    }

    /**
     * Batch-sync device state to connected nodes using a single user query, in-memory group matching,
     * and one Redis pipeline read—excluding legacy SNAT hidden relay parents.
     */
    public static function syncNodes(array $nodeIds, DeviceStateService $deviceStateService): int
    {
        return self::syncNodesDetailed($nodeIds, $deviceStateService)['socket_accepted'];
    }
}
