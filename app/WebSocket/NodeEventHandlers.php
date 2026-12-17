<?php

namespace App\WebSocket;

use App\Models\NodeSyncDelivery;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\DeviceStateService;
use App\Services\DeviceSync;
use App\Services\NodeRegistry;
use App\Services\NodeSyncService;
use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Workerman\Connection\TcpConnection;

class NodeEventHandlers
{
    /**
     * Handle pong heartbeat
     */
    public static function handlePong(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);
    }

    /**
     * Handle node status update
     */
    public static function handleNodeStatus(TcpConnection $conn, int $nodeId, array $data): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $nodeType = strtoupper($node->type);
        Cache::put(\App\Utils\CacheKey::get('SERVER_' . $nodeType . '_LAST_CHECK_AT', $nodeId), time(), 3600);
        ServerService::updateMetrics($node, $data);

        Log::debug("[WS] Node#{$nodeId} status updated");
    }

    /**
     * Handle device report from node
     * 
     * 数据格式: {"event": "report.devices", "data": {userId: [ip1, ip2, ...], ...}}
     */
    public static function handleDeviceReport(TcpConnection $conn, int $nodeId, array $data): void
    {
        $service = app(DeviceStateService::class);
        $node = Server::find($nodeId);
        if ($node && DeviceSync::isHiddenRelayParent($node)) {
            $service->clearAllNodeDevices($nodeId);
            return;
        }

        if (isset($data['devices']) && is_array($data['devices'])) {
            $data = $data['devices'];
        }

        // Get old data
        $oldDevices = $service->getNodeDevices($nodeId);
        $legacyRelayIps = DeviceSync::getLegacyRelayIps();

        $newDevices = [];
        foreach ($data as $userId => $ips) {
            if (is_numeric($userId) && is_array($ips)) {
                $filtered = DeviceSync::filterNonRelayIps($ips, $legacyRelayIps);
                if (!empty($filtered)) {
                    $newDevices[(int) $userId] = $filtered;
                }
            }
        }

        // Calculate diff
        $removedUsers = array_diff_key($oldDevices, $newDevices);

        // Handle removed users
        foreach ($removedUsers as $userId => $ips) {
            $service->removeNodeDevices($nodeId, $userId);
            $service->notifyUpdate($userId);
        }

        // Handle new/updated users
        foreach ($newDevices as $userId => $ips) {
            $service->setDevices($userId, $nodeId, $ips);
        }

        // Mark for push
        Redis::sadd('device:push_pending_nodes', $nodeId);

        Log::debug("[WS] Node#{$nodeId} synced " . count($newDevices) . " users, removed " . count($removedUsers));
    }

    /**
     * Handle device state request from node
     */
    public static function handleDeviceRequest(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        $node = Server::find($nodeId);
        if (!$node || DeviceSync::isHiddenRelayParent($node)) {
            return;
        }

        $users = ServerService::getAvailableUsers($node);
        $userIds = $users->pluck('id')->toArray();

        $service = app(DeviceStateService::class);
        $devices = self::stripLegacyRelayIpsFromDeviceMap($service->getUsersDevices($userIds));

        NodeRegistry::send($nodeId, 'sync.devices', [
            'users' => $devices,
        ]);

        Log::debug("[WS] Node#{$nodeId} requested devices, sent " . count($devices) . " users");
    }

    /**
     * Push device state to node
     */
    public static function pushDeviceStateToNode(int $nodeId, DeviceStateService $service): void
    {
        $node = Server::find($nodeId);
        if (!$node || DeviceSync::isHiddenRelayParent($node)) {
            return;
        }

        $users = ServerService::getAvailableUsers($node);
        $userIds = $users->pluck('id')->toArray();
        $devices = self::stripLegacyRelayIpsFromDeviceMap($service->getUsersDevices($userIds));

        NodeRegistry::send($nodeId, 'sync.devices', [
            'users' => $devices
        ]);

        Log::debug("[WS] Pushed device state to node#{$nodeId}: " . count($devices) . " users");
    }

    private static function stripLegacyRelayIpsFromDeviceMap(array $devices): array
    {
        $legacyRelayIps = DeviceSync::getLegacyRelayIps();
        if (empty($legacyRelayIps) || empty($devices)) {
            return $devices;
        }
        foreach ($devices as $uid => $ips) {
            $filtered = DeviceSync::filterNonRelayIps((array) $ips, $legacyRelayIps);
            if (empty($filtered)) {
                unset($devices[$uid]);
            } else {
                $devices[$uid] = $filtered;
            }
        }
        return $devices;
    }

    /**
     * Push full config + users to newly connected node
     */
    public static function pushFullSync(TcpConnection $conn, Server $node): void
    {
        $nodeId = (int) $node->id;
        $configDelivery = NodeSyncService::persistNodeDelivery($nodeId, 'sync.config');
        $config = ServerService::buildNodeConfig($node);
        $configSent = NodeRegistry::send($nodeId, 'sync.config', [
            'config' => $config,
            'revision' => $configDelivery->revision,
            'delivery_id' => $configDelivery->id,
        ]);
        $configDelivery->forceFill([
            'status' => $configSent ? NodeSyncDelivery::STATUS_SOCKET_ACCEPTED : NodeSyncDelivery::STATUS_FAILED,
            'published_at' => now()->timestamp,
            'socket_accepted_at' => $configSent ? now()->timestamp : null,
            'attempts' => 1,
            'next_retry_at' => $configSent ? null : (now()->timestamp + 10),
            'last_error' => $configSent ? null : 'Initial pushFullSync config send failed',
        ])->save();

        $usersDelivery = NodeSyncService::persistNodeDelivery($nodeId, 'sync.users');
        $users = ServerService::getAvailableUsers($node)->toArray();
        $usersSent = NodeRegistry::send($nodeId, 'sync.users', [
            'users' => $users,
            'revision' => $usersDelivery->revision,
            'delivery_id' => $usersDelivery->id,
        ]);
        $usersDelivery->forceFill([
            'status' => $usersSent ? NodeSyncDelivery::STATUS_SOCKET_ACCEPTED : NodeSyncDelivery::STATUS_FAILED,
            'published_at' => now()->timestamp,
            'socket_accepted_at' => $usersSent ? now()->timestamp : null,
            'attempts' => 1,
            'next_retry_at' => $usersSent ? null : (now()->timestamp + 10),
            'last_error' => $usersSent ? null : 'Initial pushFullSync users send failed',
        ])->save();

        Log::info("[WS] Full sync pushed to node#{$nodeId}", [
            'users' => count($users),
        ]);
    }

    /**
     * Handle WebSocket traffic submission with durable report_id contract.
     */
    public static function handleTrafficReport(TcpConnection $conn, int $nodeId, array $data): void
    {
        $node = Server::find($nodeId);
        if (!$node) {
            return;
        }
        $traffic = is_array($data['traffic'] ?? null) ? $data['traffic'] : [];
        $reportId = is_string($data['report_id'] ?? null) ? $data['report_id'] : null;
        $sourceKey = !empty($conn->machineId) ? "machine:{$conn->machineId}:node:{$nodeId}" : "node:{$nodeId}";
        $res = ServerService::processTraffic($node, $traffic, $reportId, $sourceKey);

        NodeRegistry::send($nodeId, 'report.ack', [
            'report_id' => $reportId,
            'accepted' => (bool) ($res['accepted'] ?? false),
            'duplicate' => (bool) ($res['duplicate'] ?? false),
            'conflict' => (bool) ($res['conflict'] ?? false),
        ]);
    }

    /**
     * Handle node confirmation (sync.ack) after applying a revisioned sync frame.
     */
    public static function handleSyncAck(TcpConnection $conn, int $nodeId, array $data): void
    {
        $now = now()->timestamp;
        $deliveryId = isset($data['delivery_id']) ? (int) $data['delivery_id'] : 0;
        $revision = isset($data['revision']) ? (int) $data['revision'] : 0;
        $status = strtolower((string) ($data['status'] ?? 'applied'));

        $delivery = null;
        if ($deliveryId > 0) {
            $delivery = NodeSyncDelivery::where('id', $deliveryId)->where('node_id', $nodeId)->first();
        }
        if (!$delivery && $revision > 0) {
            $delivery = NodeSyncDelivery::where('node_id', $nodeId)
                ->where('revision', $revision)
                ->orderByDesc('id')
                ->first();
        }

        if ($status !== 'applied' && $status !== 'ok') {
            if ($delivery) {
                $attempts = (int) $delivery->attempts + 1;
                $delivery->forceFill([
                    'status' => NodeSyncDelivery::STATUS_FAILED,
                    'attempts' => $attempts,
                    'next_retry_at' => $now + min(300, 10 * (2 ** min($attempts - 1, 5))),
                    'last_error' => substr((string) ($data['error'] ?? 'Node failed to apply update'), 0, 500),
                ])->save();
            }
            return;
        }

        if ($delivery) {
            $delivery->forceFill([
                'status' => NodeSyncDelivery::STATUS_CONFIRMED,
                'confirmed_at' => $now,
                'socket_accepted_at' => $delivery->socket_accepted_at ?? $now,
                'last_error' => null,
            ])->save();

            if ($delivery->user_id !== null) {
                NodeSyncDelivery::where('node_id', $nodeId)
                    ->where('user_id', $delivery->user_id)
                    ->where('revision', '<', $delivery->revision)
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
            }
        } elseif ($revision > 0) {
            NodeSyncDelivery::where('node_id', $nodeId)
                ->where('revision', '<=', $revision)
                ->whereIn('status', [
                    NodeSyncDelivery::STATUS_PUBLISHED,
                    NodeSyncDelivery::STATUS_SOCKET_ACCEPTED,
                ])
                ->update([
                    'status' => NodeSyncDelivery::STATUS_CONFIRMED,
                    'confirmed_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        Server::where('id', $nodeId)->update([
            'last_sync_success_at' => $now,
            'supports_sync_ack' => true,
        ]);
        if (!empty($conn->machineId)) {
            ServerMachine::where('id', (int) $conn->machineId)->update([
                'last_sync_success_at' => $now,
                'supports_sync_ack' => true,
            ]);
        }
    }
}
