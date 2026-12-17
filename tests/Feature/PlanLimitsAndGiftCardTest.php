<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\UserController;
use App\Http\Requests\Admin\UserGenerate;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\DeviceLeaseService;
use App\Services\GiftCardService;
use App\Services\OrderService;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlanLimitsAndGiftCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_create_bulk_generate_and_trial_plan_copy_all_limits(): void
    {
        $group = new ServerGroup();
        $group->name = 'Limit Group';
        $group->save();

        $plan = Plan::create([
            'name' => 'Pro Plan',
            'group_id' => $group->id,
            'transfer_enable' => 50,
            'speed_limit' => 100,
            'device_limit' => 4,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);

        // 1. Single admin create copies plan device_limit/speed_limit/group_id/transfer_enable.
        $created = app(UserService::class)->createUser([
            'email' => 'single-create@example.test',
            'password' => 'test-password',
            'plan_id' => $plan->id,
            'expired_at' => time() + 86400,
        ]);
        $this->assertSame(4, (int) $created->device_limit);
        $this->assertSame(100, (int) $created->speed_limit);
        $this->assertSame($group->id, (int) $created->group_id);
        $this->assertSame(50 * 1073741824, (int) $created->transfer_enable);

        // 2. Bulk generate without explicit device_limit inherits plan device_limit.
        $genReq = UserGenerate::create('/api/v2/admin/user/generate', 'POST', [
            'email_prefix' => 'batchuser',
            'email_suffix' => 'example.test',
            'generate_count' => 2,
            'plan_id' => $plan->id,
            'expired_at' => time() + 86400,
        ]);
        $genReq->setContainer(app());
        $genReq->validateResolved();
        $genResp = app(UserController::class)->generate($genReq);
        $this->assertSame(200, $genResp->getStatusCode());
        $batchUser = User::where('email', 'batchuser_1@example.test')->firstOrFail();
        $this->assertSame(4, (int) $batchUser->device_limit);

        // 3. Fractional try_out_hour (0.5h = 1800s) + copied device_limit/speed_limit.
        admin_setting([
            'try_out_plan_id' => $plan->id,
            'try_out_hour' => '0.5',
        ]);
        $before = time();
        $trialUser = app(UserService::class)->createUser([
            'email' => 'trial@example.test',
            'password' => 'test-password',
        ]);
        $this->assertSame(4, (int) $trialUser->device_limit);
        $this->assertSame(100, (int) $trialUser->speed_limit);
        $this->assertGreaterThanOrEqual($before + 1795, (int) $trialUser->expired_at);
        $this->assertLessThanOrEqual(time() + 1810, (int) $trialUser->expired_at);
    }

    public function test_gift_card_rewards_preserve_unlimited_and_period_reset_preserves_limits(): void
    {
        $group = new ServerGroup();
        $group->name = 'GC Group';
        $group->save();

        $limitedPlan = Plan::create([
            'name' => 'Limited Plan',
            'group_id' => $group->id,
            'transfer_enable' => 20,
            'speed_limit' => 80,
            'device_limit' => 3,
            'prices' => ['monthly' => 10, 'reset_traffic' => 5],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);

        // Mystery card adding plan_id + 2 device_limit slots onto user with limited plan.
        $tpl = GiftCardTemplate::create([
            'name' => 'Plan + Device Bonus',
            'type' => GiftCardTemplate::TYPE_PLAN,
            'status' => 1,
            'rewards' => [
                'plan_id' => $limitedPlan->id,
                'plan_validity_days' => 30,
                'device_limit' => 2,
            ],
            'admin_id' => 1,
        ]);
        GiftCardCode::create(['template_id' => $tpl->id, 'code' => 'GCPLANDV1', 'max_usage' => 2]);

        $uLimited = User::withoutEvents(fn () => User::create([
            'email' => 'gc-limited@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
        ]));
        (new GiftCardService('GCPLANDV1'))->setUser($uLimited)->validate()->redeem();
        $uLimited->refresh();
        $this->assertSame($limitedPlan->id, (int) $uLimited->plan_id);
        $this->assertSame(5, (int) $uLimited->device_limit);

        // User with null (unlimited) device_limit receives +device_limit reward -> MUST stay unlimited (null).
        $unlimitedPlan = Plan::create([
            'name' => 'Unlimited Device Plan',
            'group_id' => $group->id,
            'transfer_enable' => 20,
            'speed_limit' => null,
            'device_limit' => null,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);
        $tplUnlim = GiftCardTemplate::create([
            'name' => 'Unlimited Plan + Device Bonus',
            'type' => GiftCardTemplate::TYPE_PLAN,
            'status' => 1,
            'rewards' => ['plan_id' => $unlimitedPlan->id, 'plan_validity_days' => 30, 'device_limit' => 2],
            'admin_id' => 1,
        ]);
        GiftCardCode::create(['template_id' => $tplUnlim->id, 'code' => 'GCUNLIM1', 'max_usage' => 1]);
        $uUnlimited = User::withoutEvents(fn () => User::create([
            'email' => 'gc-unlimited@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
        ]));
        (new GiftCardService('GCUNLIM1'))->setUser($uUnlimited)->validate()->redeem();
        $this->assertNull($uUnlimited->fresh()->device_limit);

        // PERIOD_RESET_TRAFFIC order preserves user's custom limits instead of overwriting from plan.
        $uLimited->forceFill(['speed_limit' => 250, 'device_limit' => 9, 'u' => 500, 'd' => 500])->save();
        $resetOrder = Order::create([
            'user_id' => $uLimited->id,
            'plan_id' => $limitedPlan->id,
            'type' => Order::TYPE_RESET_TRAFFIC,
            'period' => Plan::PERIOD_RESET_TRAFFIC,
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 500,
            'status' => Order::STATUS_PROCESSING,
        ]);
        (new OrderService($resetOrder))->open();
        $uLimited->refresh();
        $this->assertSame(0, (int) $uLimited->u);
        $this->assertSame(250, (int) $uLimited->speed_limit);
        $this->assertSame(9, (int) $uLimited->device_limit);
    }

    public function test_device_lease_fails_closed_for_limited_users_on_opaque_or_unknown_source_ips(): void
    {
        $group = new ServerGroup();
        $group->name = 'Opaque Group';
        $group->save();

        $user = User::withoutEvents(fn () => User::create([
            'email' => 'lease-guard@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => 1,
            'group_id' => $group->id,
            'expired_at' => time() + 3600,
            'transfer_enable' => 1073741824,
            'device_limit' => 1,
        ]));

        $normalNode = Server::create([
            'name' => 'Normal Edge',
            'type' => 'vless',
            'host' => '127.0.0.1',
            'port' => 24443,
            'server_port' => 24443,
            'rate' => 1,
            'group_ids' => [(string) $group->id],
            'enabled' => true,
        ]);
        $opaqueNode = Server::create([
            'name' => 'Opaque Relay Edge',
            'type' => 'vless',
            'host' => '127.0.0.1',
            'port' => 24444,
            'server_port' => 24444,
            'rate' => 1,
            'group_ids' => [(string) $group->id],
            'enabled' => true,
            'protocol_settings' => ['device_identity' => 'opaque_relay'],
        ]);

        // Legacy SNAT relay node + hidden show=0 parent triggers known legacy relay IP rejection.
        $hiddenBackend = Server::create([
            'name' => 'Hidden Backend',
            'type' => 'vmess',
            'host' => '198.51.100.88',
            'port' => 10443,
            'server_port' => 10443,
            'rate' => 1,
            'group_ids' => [(string) $group->id],
            'show' => false,
            'enabled' => true,
        ]);
        Server::create([
            'name' => 'Relay Front',
            'type' => 'vmess',
            'host' => '198.51.100.77',
            'port' => 10443,
            'server_port' => 10443,
            'rate' => 1,
            'parent_id' => $hiddenBackend->id,
            'group_ids' => [(string) $group->id],
            'show' => true,
            'enabled' => true,
        ]);

        $svc = app(DeviceLeaseService::class);
        $lease = bin2hex(random_bytes(16));

        $this->assertFalse($svc->apply($normalNode, 'claim', $user->id, '0.0.0.0', $lease, $user));
        $this->assertFalse($svc->apply($normalNode, 'claim', $user->id, '::', $lease, $user));
        $this->assertFalse($svc->apply($opaqueNode, 'claim', $user->id, '203.0.113.10', $lease, $user));
        $this->assertFalse($svc->apply($normalNode, 'claim', $user->id, '198.51.100.77', $lease, $user));

        // Positive control for limited user on normal node, plus unlimited user permitted on opaque relay.
        $uUnlim = User::withoutEvents(fn () => User::create([
            'email' => 'lease-unlim@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => 1,
            'group_id' => $group->id,
            'expired_at' => time() + 3600,
            'transfer_enable' => 1073741824,
            'device_limit' => 0,
        ]));
        Redis::shouldReceive('eval')->twice()->andReturn(1);
        $this->assertTrue($svc->apply($normalNode, 'claim', $user->id, '203.0.113.10', $lease, $user));
        $this->assertTrue($svc->apply($opaqueNode, 'claim', $uUnlim->id, '203.0.113.10', $lease, $uUnlim));
    }
}
