<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\PlanController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Http\Requests\Admin\PlanSave;
use App\Models\NodeSyncDelivery;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\NodeSyncService;
use App\WebSocket\NodeEventHandlers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class NodeSyncDurabilityTest extends TestCase
{
    use RefreshDatabase;

    private function makeNodeAndUser(array $userAttrs = []): array
    {
        $group = new ServerGroup();
        $group->name = 'Sync Group';
        $group->save();

        $plan = Plan::create([
            'name' => 'Sync Plan',
            'group_id' => $group->id,
            'transfer_enable' => 10,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);

        $node = Server::create([
            'name' => 'Sync Node 1',
            'type' => 'vless',
            'host' => '127.0.0.1',
            'port' => 24443,
            'server_port' => 24443,
            'rate' => 1,
            'group_ids' => [(string) $group->id],
            'enabled' => true,
        ]);

        $user = User::create(array_merge([
            'email' => 'nodesync-' . bin2hex(random_bytes(3)) . '@example.test',
            'password' => bcrypt('secret-password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => $group->id,
            'plan_id' => $plan->id,
            'transfer_enable' => 1073741824,
            'expired_at' => time() + 3600,
        ], $userAttrs));

        return [$group, $plan, $node, $user];
    }

    public function test_failed_push_remains_retryable_and_renewal_supersedes_removal(): void
    {
        [, , $node, $user] = $this->makeNodeAndUser();

        // User created -> durable add delivery created. Make user expired and expire check creates removal.
        NodeSyncDelivery::query()->delete();
        $user->update(['expired_at' => time() - 60]);
        $removal = NodeSyncDelivery::where('user_id', $user->id)->where('node_id', $node->id)->latest('id')->firstOrFail();
        $this->assertSame('remove', $removal->desired_action);

        // Node is offline so retry marks failed cleanly without losing the delivery.
        Cache::forget("node_ws_alive:{$node->id}");
        $summary = NodeSyncService::deliverPending($user->id);
        $this->assertSame(1, $summary['targeted']);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(NodeSyncDelivery::STATUS_FAILED, $removal->fresh()->status);

        // Now user renews before node comes back online.
        $user->update(['expired_at' => time() + 86400]);
        $latest = NodeSyncDelivery::where('user_id', $user->id)->where('node_id', $node->id)->latest('id')->firstOrFail();
        $this->assertSame('add', $latest->desired_action);
        $this->assertSame(NodeSyncDelivery::STATUS_SUPERSEDED, $removal->fresh()->status);

        // Mark delivery ack confirmed via handleSyncAck.
        $conn = \Mockery::mock(TcpConnection::class);
        $conn->machineId = null;
        NodeEventHandlers::handleSyncAck($conn, (int) $node->id, [
            'delivery_id' => $latest->id,
            'revision' => $latest->revision,
            'status' => 'applied',
        ]);

        $this->assertSame(NodeSyncDelivery::STATUS_CONFIRMED, $latest->fresh()->status);
        $this->assertTrue((bool) $node->fresh()->supports_sync_ack);
    }

    public function test_plan_force_update_and_admin_resync_and_expired_users_command(): void
    {
        [$group, $plan, $node, $user] = $this->makeNodeAndUser();
        NodeSyncDelivery::query()->delete();

        $req = PlanSave::create('/api/v2/admin/plan/save', 'POST', [
            'id' => $plan->id,
            'name' => $plan->name,
            'group_id' => $group->id,
            'transfer_enable' => 20,
            'speed_limit' => 50,
            'device_limit' => 3,
            'force_update' => true,
        ]);
        $req->setContainer(app());
        $req->validateResolved();
        app(PlanController::class)->save($req);

        $this->assertSame(3, (int) $user->fresh()->device_limit);
        $this->assertSame(1, NodeSyncDelivery::where('node_id', $node->id)->where('event', 'sync.users')->count());

        // Admin resync & syncStatus controller endpoints.
        $resyncResp = app(UserController::class)->resync(Request::create('/resync', 'POST', ['id' => $user->id]));
        $this->assertSame(200, $resyncResp->getStatusCode());

        $statusResp = app(UserController::class)->syncStatus(Request::create('/syncStatus', 'GET', ['user_id' => $user->id]));
        $statusPayload = $statusResp->getData(true);
        $this->assertArrayHasKey('counts', $statusPayload['data']);

        // check:expired-users queues removal for expired unqueued users.
        NodeSyncDelivery::query()->delete();
        User::withoutEvents(fn () => User::whereKey($user->id)->update(['expired_at' => time() - 10]));
        $this->assertSame(0, Artisan::call('check:expired-users'));
        $expiredDelivery = NodeSyncDelivery::where('user_id', $user->id)->where('node_id', $node->id)->first();
        $this->assertNotNull($expiredDelivery);
        $this->assertSame('remove', $expiredDelivery->desired_action);
    }
}
