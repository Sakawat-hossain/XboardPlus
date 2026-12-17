<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\NodeSyncDelivery;
use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DataHealthService
{
    public function summary(?int $retentionDays = null): array
    {
        $days = max(1, $retentionDays ?? (int) admin_setting('session_retention_days', 90));
        $cutoffDt = now()->subDays($days);

        $orphanTicketMessages = Schema::hasTable('v2_ticket_message')
            ? DB::table('v2_ticket_message')
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('v2_ticket')
                        ->whereColumn('v2_ticket.id', 'v2_ticket_message.ticket_id');
                })
                ->count()
            : 0;

        $orphanResetLogs = Schema::hasTable('v2_traffic_reset_logs')
            ? DB::table('v2_traffic_reset_logs')
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('v2_user')
                        ->whereColumn('v2_user.id', 'v2_traffic_reset_logs.user_id');
                })
                ->count()
            : 0;

        $missingInviters = DB::table('v2_user')
            ->whereNotNull('invite_user_id')
            ->where('invite_user_id', '>', 0)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('v2_user as inviter')
                    ->whereColumn('inviter.id', 'v2_user.invite_user_id');
            })
            ->count();

        $inactiveNodeRetries = Schema::hasTable('v2_node_sync_deliveries')
            ? NodeSyncDelivery::whereIn('status', [
                NodeSyncDelivery::STATUS_PENDING,
                NodeSyncDelivery::STATUS_PUBLISHED,
                NodeSyncDelivery::STATUS_SOCKET_ACCEPTED,
                NodeSyncDelivery::STATUS_FAILED,
            ])
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('v2_server')
                        ->whereColumn('v2_server.id', 'v2_node_sync_deliveries.node_id')
                        ->where(function ($sq) {
                            $sq->where('v2_server.enabled', 1)->orWhereNull('v2_server.enabled');
                        });
                })
                ->count()
            : 0;

        $agingSessions = Schema::hasTable('personal_access_tokens')
            ? $this->agingSessionsQuery($cutoffDt)->count()
            : 0;

        return [
            'session_retention_days' => $days,
            'counts' => [
                'orphan_ticket_messages' => (int) $orphanTicketMessages,
                'orphan_reset_logs' => (int) $orphanResetLogs,
                'missing_inviters' => (int) $missingInviters,
                'inactive_node_retries' => (int) $inactiveNodeRetries,
                'aging_sessions' => (int) $agingSessions,
            ],
        ];
    }

    public function pruneSessions(?int $retentionDays = null, bool $dryRun = true, ?int $adminUserId = null, string $ip = '127.0.0.1'): array
    {
        $days = max(1, $retentionDays ?? (int) admin_setting('session_retention_days', 90));
        $cutoffDt = now()->subDays($days);

        $matched = 0;
        $deleted = 0;
        if (Schema::hasTable('personal_access_tokens')) {
            $query = $this->agingSessionsQuery($cutoffDt);
            $matched = (int) (clone $query)->count();
            if (!$dryRun && $matched > 0) {
                $deleted = (int) $query->delete();
            }
        }

        AdminAuditLog::create([
            'admin_id' => $adminUserId ?? 0,
            'action' => 'sessions.prune',
            'method' => $dryRun ? 'DRY_RUN' : 'POST',
            'uri' => 'system/dataHealth/pruneSessions',
            'ip' => $ip,
            'request_data' => json_encode([
                'retention_days' => $days,
                'dry_run' => $dryRun,
                'matched' => $matched,
                'deleted' => $deleted,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now()->timestamp,
        ]);

        return [
            'retention_days' => $days,
            'dry_run' => $dryRun,
            'matched' => $matched,
            'deleted' => $deleted,
            'cutoff' => $cutoffDt->toIso8601String(),
        ];
    }

    public function nodeCompatibility(): array
    {
        $machines = ServerMachine::orderBy('id')->get();
        $nodes = Server::orderBy('id')->get();

        $pendingByNode = [];
        if (Schema::hasTable('v2_node_sync_deliveries')) {
            $rows = NodeSyncDelivery::selectRaw('node_id, COUNT(*) as pending_count, MIN(created_at) as oldest_pending_at')
                ->whereIn('status', [
                    NodeSyncDelivery::STATUS_PENDING,
                    NodeSyncDelivery::STATUS_PUBLISHED,
                    NodeSyncDelivery::STATUS_SOCKET_ACCEPTED,
                    NodeSyncDelivery::STATUS_FAILED,
                ])
                ->groupBy('node_id')
                ->get();
            foreach ($rows as $row) {
                $pendingByNode[(int) $row->node_id] = [
                    'pending_count' => (int) $row->pending_count,
                    'oldest_pending_at' => $row->oldest_pending_at ? (int) $row->oldest_pending_at : null,
                ];
            }
        }

        return [
            'machines' => $machines->map(fn (ServerMachine $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'is_active' => (bool) $m->is_active,
                'agent_version' => $m->agent_version,
                'supports_report_id' => (bool) $m->supports_report_id,
                'supports_sync_ack' => (bool) $m->supports_sync_ack,
                'supports_device_leases' => (bool) $m->supports_device_leases,
                'last_seen_at' => $m->last_seen_at ? (int) $m->last_seen_at : null,
                'last_sync_success_at' => $m->last_sync_success_at ? (int) $m->last_sync_success_at : null,
            ])->values()->all(),
            'nodes' => $nodes->map(function (Server $n) use ($pendingByNode) {
                $pending = $pendingByNode[(int) $n->id] ?? ['pending_count' => 0, 'oldest_pending_at' => null];
                return [
                    'id' => $n->id,
                    'name' => $n->name,
                    'type' => $n->type,
                    'machine_id' => $n->machine_id,
                    'enabled' => (bool) ($n->enabled ?? true),
                    'agent_version' => $n->agent_version,
                    'supports_report_id' => (bool) $n->supports_report_id,
                    'supports_sync_ack' => (bool) $n->supports_sync_ack,
                    'supports_device_leases' => (bool) $n->supports_device_leases,
                    'last_sync_success_at' => $n->last_sync_success_at ? (int) $n->last_sync_success_at : null,
                    'pending_deliveries' => $pending['pending_count'],
                    'oldest_pending_change_at' => $pending['oldest_pending_at'],
                ];
            })->values()->all(),
        ];
    }

    protected function agingSessionsQuery($cutoffDt)
    {
        $nowDt = now();
        return DB::table('personal_access_tokens')
            ->where(function ($q) use ($cutoffDt, $nowDt) {
                $q->where(function ($sq) use ($cutoffDt) {
                    $sq->whereNotNull('last_used_at')->where('last_used_at', '<', $cutoffDt);
                })
                    ->orWhere(function ($sq) use ($cutoffDt) {
                        $sq->whereNull('last_used_at')->where('created_at', '<', $cutoffDt);
                    })
                    ->orWhere(function ($sq) use ($nowDt) {
                        $sq->whereNotNull('expires_at')->where('expires_at', '<', $nowDt);
                    });
            });
    }
}
