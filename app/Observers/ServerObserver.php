<?php

namespace App\Observers;

use App\Models\Server;
use App\Services\NodeSyncService;
use Illuminate\Support\Facades\DB;

class ServerObserver
{
    /** @var \WeakMap<Server, ?int> */
    private \WeakMap $previousMachineIds;

    public function __construct()
    {
        $this->previousMachineIds = new \WeakMap();
    }

    public function updating(Server $server): void
    {
        $original = $server->getOriginal('machine_id');
        $this->previousMachineIds[$server] = $original !== null ? (int) $original : null;
    }

    public function created(Server $server): void
    {
        $machineId = $server->machine_id ? (int) $server->machine_id : null;
        DB::afterCommit(function () use ($machineId) {
            $this->notifyMachineNodesChanged($machineId);
        });
    }

    public function updated(Server $server): void
    {
        $oldMachineId = $this->previousMachineIds[$server] ?? ($server->getOriginal('machine_id') !== null ? (int) $server->getOriginal('machine_id') : null);
        unset($this->previousMachineIds[$server]);

        $changedGroupIds = $server->wasChanged('group_ids');
        $changedConfig = $server->wasChanged([
            'server_port',
            'protocol_settings',
            'type',
            'route_ids',
            'custom_outbounds',
            'custom_routes',
            'cert_config',
        ]);
        $changedMachineOrEnabled = $server->wasChanged(['machine_id', 'enabled']);
        $serverId = (int) $server->id;
        $newMachineId = $server->machine_id ? (int) $server->machine_id : null;

        DB::afterCommit(function () use ($changedGroupIds, $changedConfig, $changedMachineOrEnabled, $serverId, $newMachineId, $oldMachineId) {
            if ($changedGroupIds) {
                NodeSyncService::notifyFullSync($serverId);
            } elseif ($changedConfig) {
                NodeSyncService::notifyConfigUpdated($serverId);
            }

            if ($changedMachineOrEnabled) {
                $this->notifyMachineChange($newMachineId, $oldMachineId);
            }
        });
    }

    public function deleted(Server $server): void
    {
        $rawOriginal = $server->getOriginal('machine_id') ?: $server->machine_id;
        $machineId = $rawOriginal ? (int) $rawOriginal : null;
        DB::afterCommit(function () use ($machineId) {
            $this->notifyMachineChange(null, $machineId);
        });
    }

    private function notifyMachineChange(?int $newMachineId, ?int $oldMachineId): void
    {
        $notified = [];

        if ($newMachineId) {
            NodeSyncService::notifyMachineNodesChanged($newMachineId);
            $notified[] = $newMachineId;
        }

        if ($oldMachineId && !in_array($oldMachineId, $notified, true)) {
            NodeSyncService::notifyMachineNodesChanged($oldMachineId);
        }
    }

    private function notifyMachineNodesChanged(?int $machineId): void
    {
        if ($machineId) {
            NodeSyncService::notifyMachineNodesChanged($machineId);
        }
    }
}
