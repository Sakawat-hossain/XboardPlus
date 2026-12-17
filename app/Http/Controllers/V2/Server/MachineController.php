<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Models\NodeEnrollmentToken;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Services\ServerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * machine controller
 */
class MachineController extends Controller
{
    /**
     * Exchange a short-lived single-use enrollment token for machine credentials.
     */
    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'machine_id' => 'required|integer|exists:v2_server_machine,id',
            'enroll_token' => 'required|string|min:16|max:256',
        ]);

        $tokenHash = hash('sha256', (string) $data['enroll_token']);
        $now = now()->timestamp;

        $machineToken = DB::transaction(function () use ($data, $tokenHash, $now) {
            $tokenRow = NodeEnrollmentToken::where('machine_id', (int) $data['machine_id'])
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (!$tokenRow || $tokenRow->used_at !== null || (int) $tokenRow->expires_at < $now) {
                return null;
            }

            $machine = ServerMachine::where('id', (int) $data['machine_id'])->lockForUpdate()->first();
            if (!$machine || !$machine->is_active) {
                return null;
            }

            $tokenRow->forceFill(['used_at' => $now])->save();

            return [
                'machine_id' => $machine->id,
                'token' => $machine->token,
            ];
        }, 3);

        if ($machineToken === null) {
            return response()->json(['message' => 'Enrollment token invalid, expired, or already used'], 403);
        }

        return response()->json($machineToken);
    }

    /**
     * get nodes list for machine
     */
    public function nodes(Request $request): JsonResponse
    {
        $machine = $this->authenticateMachine($request);

        $nodes = ServerService::getMachineNodes($machine)
            ->map(fn($node) => [
                'id' => $node->id,
                'type' => $node->type,
                'name' => $node->name,
            ])->values();

        return response()->json([
            'nodes' => $nodes,
            'base_config' => [
                'push_interval' => (int) admin_setting('server_push_interval', 60),
                'pull_interval' => (int) admin_setting('server_pull_interval', 60),
            ],
        ]);
    }

    /**
     * report machine status
     */
    public function status(Request $request): JsonResponse
    {
        $request->validate([
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'nullable|integer|min:0',
            'swap.used' => 'nullable|integer|min:0',
            'disk.total' => 'nullable|integer|min:0',
            'disk.used' => 'nullable|integer|min:0',
            'net.in_speed' => 'nullable|numeric|min:0',
            'net.out_speed' => 'nullable|numeric|min:0',
        ]);

        $machine = $this->authenticateMachine($request);
        $recordedAt = now()->timestamp;

        $loadStatus = [
            'cpu' => (float) $request->input('cpu'),
            'mem' => [
                'total' => (int) $request->input('mem.total'),
                'used' => (int) $request->input('mem.used'),
            ],
            'swap' => [
                'total' => (int) $request->input('swap.total', 0),
                'used' => (int) $request->input('swap.used', 0),
            ],
            'disk' => [
                'total' => (int) $request->input('disk.total', 0),
                'used' => (int) $request->input('disk.used', 0),
            ],
            'updated_at' => $recordedAt,
        ];

        $netInSpeed = $request->input('net.in_speed');
        $netOutSpeed = $request->input('net.out_speed');

        if ($netInSpeed !== null && $netOutSpeed !== null) {
            $loadStatus['net'] = [
                'in_speed' => (float) $netInSpeed,
                'out_speed' => (float) $netOutSpeed,
            ];
        }

        $machineUpdates = [
            'load_status' => $loadStatus,
            'last_seen_at' => $recordedAt,
        ];
        $agentVersion = $request->input('agent_version') ?? $request->header('X-XboardPlus-Agent-Version');
        if (is_string($agentVersion) && $agentVersion !== '') {
            $machineUpdates['agent_version'] = substr($agentVersion, 0, 64);
        }
        $capsHeader = (string) $request->header('X-XboardPlus-Capabilities', '');
        $capsList = array_filter(array_map('trim', explode(',', strtolower($capsHeader))));
        if (in_array('report_id', $capsList, true) || $request->boolean('supports_report_id')) {
            $machineUpdates['supports_report_id'] = true;
        }
        if (in_array('sync_ack', $capsList, true) || $request->boolean('supports_sync_ack')) {
            $machineUpdates['supports_sync_ack'] = true;
        }
        if (in_array('device_leases', $capsList, true) || $request->boolean('supports_device_leases') || $request->header('X-XboardPlus-Device-Leases') === '1') {
            $machineUpdates['supports_device_leases'] = true;
        }

        $machine->forceFill($machineUpdates)->save();

        $historyData = [
            'machine_id' => $machine->id,
            'cpu' => (float) $request->input('cpu'),
            'mem_total' => (int) $request->input('mem.total'),
            'mem_used' => (int) $request->input('mem.used'),
            'disk_total' => (int) $request->input('disk.total', 0),
            'disk_used' => (int) $request->input('disk.used', 0),
            'recorded_at' => $recordedAt,
        ];

        if ($netInSpeed !== null && $netOutSpeed !== null) {
            $historyData['net_in_speed'] = (float) $netInSpeed;
            $historyData['net_out_speed'] = (float) $netOutSpeed;
        }

        ServerMachineLoadHistory::create($historyData);

        // Time-based cleanup: keep 24h of data, runs on ~5% of requests
        if (random_int(1, 20) === 1) {
            ServerMachineLoadHistory::query()
                ->where('machine_id', $machine->id)
                ->where('recorded_at', '<', now()->subDay()->timestamp)
                ->delete();
        }

        return response()->json(['data' => true]);
    }

    private function authenticateMachine(Request $request): ServerMachine
    {
        $request->validate([
            'machine_id' => 'required|integer',
            'token' => 'required|string',
        ]);

        $token = (string) $request->input('token');
        $machine = ServerMachine::where('id', $request->input('machine_id'))->first();

        if (!$machine || !hash_equals((string) $machine->token, $token) || !$machine->is_active) {
            abort(403, 'Machine not found or disabled');
        }

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();

        return $machine;
    }
}
