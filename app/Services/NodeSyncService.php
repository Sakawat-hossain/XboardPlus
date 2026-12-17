<?php

namespace App\Services;

use App\Models\NodeSyncDelivery;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class NodeSyncService
{
    /**
     * Check if node has active WS connection.
     */
    public static function isNodeOnline(int $nodeId): bool
    {
        return (bool) Cache::get("node_ws_alive:{$nodeId}");
    }

    /**
     * Persist durable sync deliveries for all enabled nodes serving any of the given group IDs.
     * Older unconfirmed deliveries for the same (node_id, user_id) are superseded.
     *
     * @param array<int, int|string|null> $groupIds
     * @return array<int, NodeSyncDelivery>
     */
    public static function persistUserDeliveries(int $userId, array $groupIds, string $desiredAction = 'sync'): array
    {
        $groupStrings = array_values(array_unique(array_filter(
            array_map(fn ($gid) => $gid !== null ? (string) $gid : '', $groupIds),
            fn (string $gid) => $gid !== '' && $gid !== '0'
        )));
        if ($userId <= 0 || empty($groupStrings)) {
            return [];
        }

        $servers = Server::query()
            ->where(function ($q) {
                $q->where('enabled', 1)->orWhereNull('enabled');
            })
            ->get()
            ->filter(function (Server $server) use ($groupStrings) {
                $nodeGroups = array_map('strval', $server->group_ids ?? []);
                return !empty(array_intersect($groupStrings, $nodeGroups));
            });

        $deliveries = [];
        $now = now()->timestamp;
        foreach ($servers as $server) {
            NodeSyncDelivery::where('node_id', $server->id)
                ->where('user_id', $userId)
                ->whereIn('status', [
                    NodeSyncDelivery::STATUS_PENDING,
                    NodeSyncDelivery::STATUS_PUBLISHED,
                    NodeSyncDelivery::STATUS_SOCKET_ACCEPTED,
                    NodeSyncDelivery::STATUS_FAILED,
                ])
                ->update([
                    'status' => NodeSyncDelivery::STATUS_SUPERSEDED,
                    'updated_at' => $now,
                ]);

            $deliveries[] = NodeSyncDelivery::create([
                'node_id' => $server->id,
                'user_id' => $userId,
                'entity_type' => 'user',
                'event' => 'sync.user.delta',
                'desired_action' => $desiredAction,
                'revision' => NodeSyncDelivery::allocateRevision(),
                'status' => NodeSyncDelivery::STATUS_PENDING,
                'attempts' => 0,
                'next_retry_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $deliveries;
    }

    /**
     * Persist durable delivery for a single node-level event (e.g., config or full user sync).
     */
    public static function persistNodeDelivery(int $nodeId, string $event, array $payload = []): NodeSyncDelivery
    {
        $now = now()->timestamp;
        return NodeSyncDelivery::create([
            'node_id' => $nodeId,
            'user_id' => null,
            'entity_type' => 'node',
            'event' => $event,
            'desired_action' => 'sync',
            'revision' => NodeSyncDelivery::allocateRevision(),
            'status' => NodeSyncDelivery::STATUS_PENDING,
            'attempts' => 0,
            'next_retry_at' => $now,
            'payload' => $payload,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Deliver all pending or retry-due deliveries (optionally scoped to user or node),
     * rechecking current DB user entitlement before pushing so renewals supersede removals.
     *
     * @return array{targeted: int, published: int, socket_accepted: int, failed: int, node_confirmed: int}
     */
    public static function deliverPending(?int $userId = null, ?int $nodeId = null, int $limit = 200): array
    {
        $now = now()->timestamp;
        $deliveries = NodeSyncDelivery::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($nodeId !== null, fn ($q) => $q->where('node_id', $nodeId))
            ->whereIn('status', [NodeSyncDelivery::STATUS_PENDING, NodeSyncDelivery::STATUS_FAILED])
            ->where(function ($q) use ($now) {
                $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', $now);
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $summary = [
            'targeted' => 0,
            'published' => 0,
            'socket_accepted' => 0,
            'failed' => 0,
            'node_confirmed' => 0,
        ];

        foreach ($deliveries as $delivery) {
            $server = Server::find($delivery->node_id);
            if (!$server || ($server->enabled !== null && !$server->enabled)) {
                $delivery->forceFill([
                    'status' => NodeSyncDelivery::STATUS_SUPERSEDED,
                    'last_error' => 'Node missing or disabled',
                ])->save();
                continue;
            }

            $summary['targeted']++;

            // Recompute latest entitlement dynamically so a renewal supersedes an earlier removal.
            $event = $delivery->event;
            $data = is_array($delivery->payload) ? $delivery->payload : [];
            if ($delivery->entity_type === 'user' && $delivery->user_id !== null) {
                $user = User::find($delivery->user_id);
                $nodeGroups = array_map('strval', $server->group_ids ?? []);
                $entitled = $user && $user->isAvailable() && $user->group_id && in_array((string) $user->group_id, $nodeGroups, true);
                if ($entitled) {
                    $deviceLimit = (DeviceSync::isHiddenRelayParent($server) && !data_get($server->protocol_settings, 'opaque_relay', false))
                        ? 0
                        : $user->device_limit;
                    $event = 'sync.user.delta';
                    $data = [
                        'action' => 'add',
                        'users' => [[
                            'id' => $user->id,
                            'uuid' => $user->uuid,
                            'speed_limit' => $user->speed_limit,
                            'device_limit' => $deviceLimit,
                        ]],
                    ];
                } else {
                    $event = 'sync.user.delta';
                    $data = [
                        'action' => 'remove',
                        'users' => [['id' => (int) $delivery->user_id]],
                    ];
                }
            } elseif ($event === 'sync.config' && empty($data)) {
                $data = ['config' => ServerService::buildNodeConfig($server)];
            } elseif ($event === 'sync.users' && empty($data)) {
                $data = ['users' => ServerService::getAvailableUsers($server)->toArray()];
            }

            $data['revision'] = (int) $delivery->revision;
            $data['delivery_id'] = (int) $delivery->id;

            if (!self::isNodeOnline((int) $server->id)) {
                self::markFailed($delivery, 'Node offline');
                $summary['failed']++;
                continue;
            }

            $pushResult = self::pushWithResult((int) $server->id, $event, $data);
            if ($pushResult['ok']) {
                $delivery->forceFill([
                    'status' => NodeSyncDelivery::STATUS_PUBLISHED,
                    'published_at' => $now,
                    'attempts' => (int) $delivery->attempts + 1,
                    'last_error' => null,
                ])->save();
                $summary['published']++;
            } else {
                self::markFailed($delivery, $pushResult['error'] ?? 'Redis publish failed');
                $summary['failed']++;
            }
        }

        return $summary;
    }

    protected static function markFailed(NodeSyncDelivery $delivery, string $error): void
    {
        $attempts = (int) $delivery->attempts + 1;
        $delay = min(300, 10 * (2 ** min($attempts - 1, 5)));
        $delivery->forceFill([
            'status' => NodeSyncDelivery::STATUS_FAILED,
            'attempts' => $attempts,
            'next_retry_at' => now()->timestamp + $delay,
            'last_error' => substr($error, 0, 500),
        ])->save();
    }

    /**
     * Push node config update.
     */
    public static function notifyConfigUpdated(int $nodeId): void
    {
        $node = Server::find($nodeId);
        if (!$node || ($node->enabled !== null && !$node->enabled)) {
            return;
        }

        $delivery = self::persistNodeDelivery($nodeId, 'sync.config', []);
        if (!self::isNodeOnline($nodeId)) {
            self::markFailed($delivery, 'Node offline');
            return;
        }

        $res = self::pushWithResult($nodeId, 'sync.config', [
            'config' => ServerService::buildNodeConfig($node),
            'revision' => $delivery->revision,
            'delivery_id' => $delivery->id,
        ]);
        if ($res['ok']) {
            $delivery->forceFill(['status' => NodeSyncDelivery::STATUS_PUBLISHED, 'published_at' => now()->timestamp])->save();
        } else {
            self::markFailed($delivery, $res['error'] ?? 'publish failed');
        }
    }

    /**
     * Push all users to all nodes in the group.
     */
    public static function notifyUsersUpdatedByGroup(int $groupId): void
    {
        $groupStr = (string) $groupId;
        $servers = Server::query()
            ->where(function ($q) {
                $q->where('enabled', 1)->orWhereNull('enabled');
            })
            ->get()
            ->filter(function (Server $server) use ($groupStr) {
                return in_array($groupStr, array_map('strval', $server->group_ids ?? []), true);
            });

        foreach ($servers as $server) {
            $delivery = self::persistNodeDelivery($server->id, 'sync.users', []);
            if (!self::isNodeOnline($server->id)) {
                self::markFailed($delivery, 'Node offline');
                continue;
            }

            $users = ServerService::getAvailableUsers($server)->toArray();
            $res = self::pushWithResult($server->id, 'sync.users', [
                'users' => $users,
                'revision' => $delivery->revision,
                'delivery_id' => $delivery->id,
            ]);
            if ($res['ok']) {
                $delivery->forceFill(['status' => NodeSyncDelivery::STATUS_PUBLISHED, 'published_at' => now()->timestamp])->save();
            } else {
                self::markFailed($delivery, $res['error'] ?? 'publish failed');
            }
        }
    }

    /**
     * Push user changes (add/remove) to affected nodes.
     */
    public static function notifyUserChanged(User $user): void
    {
        if (!$user->group_id) {
            return;
        }

        $hasPending = NodeSyncDelivery::where('user_id', $user->id)
            ->whereIn('status', [NodeSyncDelivery::STATUS_PENDING, NodeSyncDelivery::STATUS_FAILED])
            ->exists();
        if (!$hasPending) {
            self::persistUserDeliveries((int) $user->id, [$user->group_id], $user->isAvailable() ? 'add' : 'remove');
        }
        self::deliverPending((int) $user->id);
    }

    /**
     * Push user removal from a specific group's nodes.
     */
    public static function notifyUserRemovedFromGroup(int $userId, int $groupId): void
    {
        if ($groupId <= 0) {
            return;
        }
        self::persistUserDeliveries($userId, [$groupId], 'remove');
        self::deliverPending($userId);
    }

    /**
     * Full sync: push config + users to a node.
     */
    public static function notifyFullSync(int $nodeId): void
    {
        self::notifyConfigUpdated($nodeId);
        $node = Server::find($nodeId);
        if (!$node || ($node->enabled !== null && !$node->enabled)) {
            return;
        }

        $delivery = self::persistNodeDelivery($nodeId, 'sync.users', []);
        if (!self::isNodeOnline($nodeId)) {
            self::markFailed($delivery, 'Node offline');
            return;
        }

        $users = ServerService::getAvailableUsers($node)->toArray();
        $res = self::pushWithResult($nodeId, 'sync.users', [
            'users' => $users,
            'revision' => $delivery->revision,
            'delivery_id' => $delivery->id,
        ]);
        if ($res['ok']) {
            $delivery->forceFill(['status' => NodeSyncDelivery::STATUS_PUBLISHED, 'published_at' => now()->timestamp])->save();
        } else {
            self::markFailed($delivery, $res['error'] ?? 'publish failed');
        }
    }

    /**
     * Notify machine that its node set has changed.
     * Always publishes via Redis so the WS process can update its in-memory registry.
     */
    public static function notifyMachineNodesChanged(int $machineId): void
    {
        $machine = ServerMachine::find($machineId);

        $nodeList = [];
        if ($machine) {
            $nodes = ServerService::getMachineNodes($machine);
            $nodeList = $nodes->map(fn ($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'name' => $n->name,
            ])->values()->toArray();
        }

        self::pushMachine($machineId, 'sync.nodes', ['nodes' => $nodeList]);
    }

    /**
     * @return array{ok: bool, subscribers: int, error: ?string}
     */
    public static function pushWithResult(int $nodeId, string $event, array $data): array
    {
        try {
            $subscribers = (int) Redis::publish('node:push', json_encode([
                'node_id' => $nodeId,
                'event' => $event,
                'data' => $data,
            ]));
            if ($subscribers <= 0) {
                return ['ok' => false, 'subscribers' => 0, 'error' => 'No active WebSocket subscriber on node:push'];
            }
            return ['ok' => true, 'subscribers' => $subscribers, 'error' => null];
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis publish failed: {$e->getMessage()}", [
                'node_id' => $nodeId,
                'event' => $event,
            ]);
            return ['ok' => false, 'subscribers' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Publish a push command to Redis — picked up by the Workerman WS server.
     */
    public static function push(int $nodeId, string $event, array $data): bool
    {
        return self::pushWithResult($nodeId, $event, $data)['ok'];
    }

    /**
     * Publish a machine-level push command to Redis — picked up by the Workerman WS server.
     */
    public static function pushMachine(int $machineId, string $event, array $data): bool
    {
        try {
            $subscribers = (int) Redis::publish('node:push', json_encode([
                'machine_id' => $machineId,
                'event' => $event,
                'data' => $data,
            ]));
            return $subscribers > 0;
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis machine publish failed: {$e->getMessage()}", [
                'machine_id' => $machineId,
                'event' => $event,
            ]);
            return false;
        }
    }
}
