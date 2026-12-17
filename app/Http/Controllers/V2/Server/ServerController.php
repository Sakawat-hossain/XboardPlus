<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use App\WebSocket\NodeWorker;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ServerController extends Controller
{
    /**
     * server handshake api
     */
    public function handshake(Request $request): JsonResponse
    {
        $node = $request->attributes->get('node_info');
        $machine = $request->attributes->get('machine_info');
        $updates = [];
        $agentVersion = $request->input('agent_version') ?? $request->header('X-XboardPlus-Agent-Version');
        if (is_string($agentVersion) && $agentVersion !== '') {
            $updates['agent_version'] = substr($agentVersion, 0, 64);
        }
        $capsHeader = (string) $request->header('X-XboardPlus-Capabilities', '');
        $capsList = array_filter(array_map('trim', explode(',', strtolower($capsHeader))));
        if (in_array('report_id', $capsList, true) || $request->boolean('supports_report_id')) {
            $updates['supports_report_id'] = true;
        }
        if (in_array('sync_ack', $capsList, true) || $request->boolean('supports_sync_ack')) {
            $updates['supports_sync_ack'] = true;
        }
        if (in_array('device_leases', $capsList, true) || $request->boolean('supports_device_leases') || $request->header('X-XboardPlus-Device-Leases') === '1') {
            $updates['supports_device_leases'] = true;
        }
        if (!empty($updates)) {
            if ($node) {
                $node->forceFill($updates)->saveQuietly();
            }
            if ($machine) {
                $machine->forceFill($updates)->saveQuietly();
            }
        }

        $websocket = ['enabled' => false];

        if ((bool) admin_setting('server_ws_enable', 1) && Cache::has(NodeWorker::HEARTBEAT_CACHE_KEY)) {
            $customUrl = trim((string) admin_setting('server_ws_url', ''));

            if ($customUrl !== '') {
                $wsUrl = rtrim($customUrl, '/');
            } else {
                $wsScheme = $request->isSecure() ? 'wss' : 'ws';
                $wsUrl = "{$wsScheme}://{$request->getHttpHost()}/ws";
            }

            $websocket = [
                'enabled' => true,
                'ws_url' => $wsUrl,
            ];
        }

        return response()->json([
            'device_leases' => ['enabled'=>true,'scope'=>'concurrent_source_ip','ttl_seconds'=>30],
            'websocket' => $websocket
        ]);
    }

    /**
     * node report api - merge traffic + alive + status + metrics
     */
    public function report(Request $request): JsonResponse
    {
        $node = $request->attributes->get('node_info');

        ServerService::touchNode($node);

        $traffic = $request->input('traffic');
        if (is_array($traffic) && !empty($traffic)) {
            $reportId = $request->input('report_id') ?? $request->header('X-Report-Id');
            $machine = $request->attributes->get('machine_info');
            $sourceKey = $machine ? ("machine:{$machine->id}:node:{$node->id}") : ("node:{$node->id}");
            $result = ServerService::processTraffic($node, $traffic, is_string($reportId) ? $reportId : null, $sourceKey);
            if (!empty($result['conflict'])) {
                return response()->json([
                    'message' => 'Traffic report conflict: different payload for the same report_id',
                    'report_id' => $reportId,
                ], 409);
            }
        }

        if ($request->has('alive')) {
            $alive = $request->input('alive');
            if (is_array($alive)) {
                ServerService::processAlive($node->id, $alive);
            }
        }

        $online = $request->input('online');
        if (is_array($online) && !empty($online)) {
            ServerService::processOnline($node, $online);
        }

        $status = $request->input('status');
        if (is_array($status) && !empty($status)) {
            ServerService::processStatus($node, $status);
        }

        $metrics = $request->input('metrics');
        if (is_array($metrics) && !empty($metrics)) {
            ServerService::updateMetrics($node, $metrics);
        }

        return response()->json(['data' => true]);
    }
}
