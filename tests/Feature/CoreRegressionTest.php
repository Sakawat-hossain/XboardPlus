<?php
namespace Tests\Feature;

use App\Jobs\NodeUserSyncJob;
use App\Models\{User, Plan, TrafficResetLog, ServerMachine};
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Schema};
use Tests\TestCase;

class CoreRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::create(array_merge([
            'email' => 'regression@example.test', 'password' => bcrypt('test-password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => (string) \Illuminate\Support\Str::uuid(),
        ], $attributes)));
    }

    public function test_database_queue_has_required_schema(): void
    {
        $this->assertTrue(Schema::hasColumns('jobs', ['queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']));
    }

    public function test_group_change_dispatches_previous_group_after_commit(): void
    {
        $user = $this->user(['group_id' => 10]);
        DB::transaction(fn () => $user->update(['group_id' => 20]));
        Bus::assertDispatched(NodeUserSyncJob::class, function ($job) {
            $old = new \ReflectionProperty($job, 'oldGroupId');
            return $old->getValue($job) === 10 && $job->afterCommit === true;
        });
    }

    public function test_stale_automatic_reset_is_not_repeated(): void
    {
        $plan = Plan::create(['name' => 'Reset test', 'transfer_enable' => 10, 'reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH]);
        $user = $this->user(['plan_id' => $plan->id, 'expired_at' => time() + 86400 * 90, 'next_reset_at' => time() - 10, 'u' => 100, 'd' => 200]);
        $stale = User::findOrFail($user->id);
        $service = app(TrafficResetService::class);
        $this->assertTrue($service->checkAndReset($user));
        User::whereKey($user->id)->update(['u' => 50]);
        $this->assertFalse($service->checkAndReset($stale));
        $this->assertSame(50, (int) $user->fresh()->u);
        $this->assertSame(1, TrafficResetLog::where('user_id', $user->id)->count());
    }

    public function test_order_reset_preserves_pending_plan_allowance(): void
    {
        $user = $this->user(['transfer_enable' => 100, 'u' => 20]);
        $user->transfer_enable = 200;
        $this->assertTrue(app(TrafficResetService::class)->performReset($user, TrafficResetLog::SOURCE_ORDER));
        $this->assertSame(200, (int) $user->fresh()->transfer_enable);
        $this->assertSame(0, (int) $user->fresh()->u);
    }

    public function test_batch_settings_uses_setting_keys_for_defaults(): void
    {
        admin_setting(['app_name' => 'Configured name']);
        $this->assertSame(['app_name' => 'Configured name', 'missing_key' => 12], admin_settings_batch(['app_name' => 'Fallback', 'missing_key' => 12]));
    }

    public function test_registered_controller_actions_exist(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            $action = $route->getActionName();
            if ($action === 'Closure' || !str_contains($action, '@')) continue;
            [$class, $method] = explode('@', $action, 2);
            $this->assertTrue(class_exists($class) && method_exists($class, $method), $action);
        }
    }

    public function test_portals_render_and_admin_api_rejects_guests(): void
    {
        $userPortal = $this->get('/');
        $userPortal->assertOk()
            ->assertSee('/theme/XboardPlus/assets/umi.js', false)
            ->assertSee('<div id="app"></div>', false);

        $adminPortal = $this->get('/admin');
        $adminPortal->assertOk()
            ->assertSee('<div id="root"></div>', false)
            ->assertSee('/assets/admin/', false);

        $this->getJson('/api/v2/admin/user/fetch')->assertForbidden();
    }

    public function test_machine_install_command_uses_xboardnodeplus_installer_url(): void
    {
        $admin = $this->user([
            'email' => 'machine-admin@example.test',
            'is_admin' => 1,
        ]);
        $machine = ServerMachine::create([
            'name' => 'node-test-01',
            'token' => ServerMachine::generateToken(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v2/admin/server/machine/installCommand?id=' . $machine->id);

        $response->assertOk();
        $command = (string) $response->json('data.command');
        $this->assertStringContainsString('https://raw.githubusercontent.com/Sakawat-hossain/xboardnodeplus/main/install.sh', $command);
        $this->assertStringContainsString('--mode machine', $command);
        $this->assertStringContainsString('--machine-id ' . $machine->id, $command);

        config(['xboardplus.node_installer_url' => 'https://example.test/custom.sh']);
        $overrideResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v2/admin/server/machine/installCommand?id=' . $machine->id);
        $overrideResponse->assertOk();
        $this->assertStringContainsString('https://example.test/custom.sh', (string) $overrideResponse->json('data.command'));
    }
}
