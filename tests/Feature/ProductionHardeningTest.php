<?php

namespace Tests\Feature;

use App\Console\Commands\NodeWatch;
use App\Http\Controllers\V1\Guest\PaymentController as GuestPaymentController;
use App\Http\Middleware\Language;
use App\Http\Requests\Passport\AuthLogin;
use App\Jobs\SendEmailJob;
use App\Models\Coupon;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\Setting as SettingModel;
use App\Models\User;
use App\Protocols\QuantumultX;
use App\Protocols\SingBox;
use App\Services\DeviceStateService;
use App\Services\DeviceSync;
use App\Services\OrderCheckoutService;
use App\Services\OrderService;
use App\Services\PaymentGuard;
use App\Services\PaymentService;
use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use App\Services\ServerService;
use App\Services\TelegramService;
use App\Services\TrafficResetService;
use App\Services\UserService;
use App\Support\HtmlSanitizer;
use App\Support\PaymentAmount;
use App\Support\Setting;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => 'user-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('SecretPass123!'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'transfer_enable' => 10737418240,
            'u' => 0,
            'd' => 0,
            'balance' => 0,
            'device_limit' => 2,
        ], $overrides));
    }

    private function createPlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Pro Plan',
            'transfer_enable' => 10,
            'prices' => ['monthly' => 2000],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'device_limit' => 3,
        ], $overrides));
    }

    public function test_payment_guard_channel_switching_fallback_and_alert_dedupe(): void
    {
        $user = $this->createUser();
        $plan = $this->createPlan();
        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 2000,
            'status' => Order::STATUS_PENDING,
        ]);

        $alipay = \App\Models\Payment::create([
            'uuid' => bin2hex(random_bytes(16)),
            'payment' => 'Epay',
            'name' => 'Alipay Tab',
            'enable' => 1,
            'handling_fee_fixed' => 50,
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'sec'],
        ]);
        $sameMerchantAlipay = \App\Models\Payment::create([
            'uuid' => bin2hex(random_bytes(16)),
            'payment' => 'Epay',
            'name' => 'Alipay Backup',
            'enable' => 1,
            'handling_fee_fixed' => 50,
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'sec'],
        ]);
        $wechat = \App\Models\Payment::create([
            'uuid' => bin2hex(random_bytes(16)),
            'payment' => 'Epay',
            'name' => 'WeChat Tab',
            'enable' => 1,
            'handling_fee_fixed' => 100,
            'config' => ['url' => 'https://wx.example.test', 'pid' => '2002', 'key' => 'wxsec'],
        ]);
        $unrelated = \App\Models\Payment::create([
            'uuid' => bin2hex(random_bytes(16)),
            'payment' => 'Epay',
            'name' => 'Uninitiated Channel',
            'enable' => 1,
            'config' => ['url' => 'https://evil.example.test', 'pid' => '9999', 'key' => 'bad'],
        ]);

        $mock = \Mockery::mock(PaymentService::class);
        $mock->shouldReceive('pay')->twice()->andReturn(
            ['type' => 1, 'data' => 'https://pay.example.test/1'],
            ['type' => 1, 'data' => 'https://wx.example.test/2']
        );
        $this->app->bind(PaymentService::class, fn () => $mock);

        $checkout = app(OrderCheckoutService::class);
        $checkout->checkout($user->id, $order->trade_no, $alipay->id);
        $checkout->checkout($user->id, $order->trade_no, $wechat->id);

        // Switching to WeChat does not invalidate earlier Alipay tab payment with its own fee.
        $this->assertSame(2050, PaymentGuard::resolveExpectedAmount($order->fresh(), $alipay, 'Epay'));
        $this->assertSame(2100, PaymentGuard::resolveExpectedAmount($order->fresh(), $wechat, 'Epay'));

        // Simulate cache expiry; fallback accepts same-merchant channel, rejects unrelated channel.
        Cache::forget('payment_guard:' . $order->trade_no);
        $this->assertSame(2050, PaymentGuard::resolveExpectedAmount($order->fresh(), $sameMerchantAlipay, 'Epay'));
        $this->assertNull(PaymentGuard::resolveExpectedAmount($order->fresh(), $unrelated, 'Epay'));

        // Admin mismatch alert deduplicates per order + channel.
        Http::fake();
        admin_setting(['telegram_bot_token' => 'test-token']);
        $this->createUser(['is_admin' => 1, 'telegram_id' => 123456, 'banned' => 0]);
        PaymentGuard::alertMismatch($order, $unrelated, 'uninitiated_or_mismatched_channel');
        PaymentGuard::alertMismatch($order, $unrelated, 'uninitiated_or_mismatched_channel');
        Http::assertSentCount(1);
    }

    public function test_cancelled_order_late_callback_credits_balance_once_and_unknown_order_fails(): void
    {
        Http::fake();
        $pm = app(PluginManager::class);
        $pm->install('mgate');
        $pm->enable('mgate');

        $user = $this->createUser(['balance' => 100]);
        $plan = $this->createPlan();
        $payment = \App\Models\Payment::create([
            'uuid' => bin2hex(random_bytes(16)),
            'payment' => 'MGate',
            'name' => 'Mgate Test',
            'enable' => 1,
            'config' => [
                'mgate_app_secret' => 'sec',
                'mgate_app_id' => 'app1',
                'mgate_source_currency' => 'CNY',
                'mgate_notify_status_field' => 'state',
                'mgate_notify_success_value' => 'paid',
            ],
        ]);
        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'payment_id' => $payment->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => 'ORD_CANCELLED_1',
            'total_amount' => 1234,
            'status' => Order::STATUS_CANCELLED,
        ]);

        PaymentGuard::recordInitiated($order->trade_no, $payment->id, 1234);

        $signPayload = function (string $tradeNo, string $callbackNo): array {
            $data = [
                'app_id' => 'app1',
                'source_currency' => 'CNY',
                'state' => 'paid',
                'out_trade_no' => $tradeNo,
                'trade_no' => $callbackNo,
                'total_amount' => '1234',
            ];
            ksort($data);
            $data['sign'] = md5(http_build_query($data) . 'sec');
            return $data;
        };

        $controller = new GuestPaymentController();
        $res1 = $controller->notify('MGate', $payment->uuid, Request::create('/cb', 'POST', $signPayload($order->trade_no, 'CB-1')));
        $this->assertSame('success', $res1);
        $this->assertSame(1334, (int) $user->fresh()->balance);

        // Duplicate callback is idempotent: no second balance credit.
        $res2 = $controller->notify('MGate', $payment->uuid, Request::create('/cb', 'POST', $signPayload($order->trade_no, 'CB-1')));
        $this->assertSame('success', $res2);
        $this->assertSame(1334, (int) $user->fresh()->balance);

        // Unknown order returns non-200 HTTP status rather than false "success".
        $resUnknown = $controller->notify('MGate', $payment->uuid, Request::create('/cb', 'POST', $signPayload('UNKNOWN_ORDER', 'CB-2')));
        $this->assertNotSame(200, $resUnknown->getStatusCode());
        $this->assertSame(422, $resUnknown->getStatusCode());
    }

    public function test_safe_return_origin_payment_amount_float_and_free_order_checkout(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $req = Request::create('https://panel.example.test/api/v1/user/order/checkout', 'POST');
        $this->assertSame('https://panel.example.test', safe_return_origin($req));
        $this->assertSame(1234, PaymentAmount::minorUnits(12.34));

        $user = $this->createUser();
        $plan = $this->createPlan(['prices' => ['monthly' => 0]]);
        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 0,
            'status' => Order::STATUS_PENDING,
        ]);

        // Free order checkout succeeds without requiring a paid payment method ID.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/user/order/checkout', ['trade_no' => $order->trade_no])
            ->assertStatus(200)
            ->assertJson(['data' => true]);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
    }

    public function test_assign_plan_permanent_vs_new_user_and_mystery_gift_card_eligibility(): void
    {
        $plan = $this->createPlan();
        $userService = app(UserService::class);

        $newUser = $this->createUser(['plan_id' => null, 'expired_at' => null]);
        $assignedNew = $userService->assignPlan($newUser, $plan, 30);
        $this->assertNotNull($assignedNew->expired_at);
        $this->assertGreaterThan(time() + 25 * 86400, (int) $assignedNew->expired_at);

        $permanentUser = $this->createUser(['plan_id' => $plan->id, 'expired_at' => null]);
        $assignedPerm = $userService->assignPlan($permanentUser, $plan, 30);
        $this->assertNull($assignedPerm->expired_at);

        // Mystery gift card filters ineligible plan reward for active users.
        $activeUser = $this->createUser(['plan_id' => $plan->id, 'expired_at' => time() + 86400]);
        $template = new GiftCardTemplate([
            'type' => GiftCardTemplate::TYPE_MYSTERY,
            'rewards' => [
                'random_rewards' => [
                    ['weight' => 100, 'plan_id' => $plan->id, 'plan_validity_days' => 30],
                    ['weight' => 1, 'balance' => 500],
                ],
            ],
        ]);
        $rewards = $template->calculateActualRewards($activeUser);
        $this->assertSame(500, $rewards['balance'] ?? null);
        $this->assertArrayNotHasKey('plan_id', $rewards);
    }

    public function test_renewal_resets_exhausted_traffic_and_cancel_restores_coupon(): void
    {
        $user = $this->createUser(['u' => 5 * 1073741824, 'd' => 6 * 1073741824, 'transfer_enable' => 10 * 1073741824]);
        $plan = $this->createPlan(['transfer_enable' => 20]);
        $user->update(['plan_id' => $plan->id, 'expired_at' => time() + 86400]);

        $coupon = Coupon::create([
            'code' => 'LIMITED5',
            'name' => 'Limited',
            'type' => 1,
            'value' => 100,
            'limit_use' => 1,
            'started_at' => time() - 60,
            'ended_at' => time() + 3600,
            'show' => 1,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'coupon_id' => $coupon->id,
            'type' => Order::TYPE_RENEWAL,
            'period' => 'month_price',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 2000,
            'status' => Order::STATUS_PENDING,
        ]);
        $coupon->decrement('limit_use');
        $this->assertSame(0, (int) $coupon->fresh()->limit_use);

        $orderService = new OrderService($order);
        $this->assertTrue($orderService->paid('CB_RENEW'));
        $this->assertSame(0, (int) $user->fresh()->u);
        $this->assertSame(0, (int) $user->fresh()->d);

        // Cancel order restores coupon usage count.
        $order2 = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'coupon_id' => $coupon->id,
            'type' => Order::TYPE_RENEWAL,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 2000,
            'status' => Order::STATUS_PENDING,
        ]);
        $this->assertTrue((new OrderService($order2))->cancel());
        $this->assertSame(1, (int) $coupon->fresh()->limit_use);
    }

    public function test_overdue_monthly_reset_sweep_and_check_commission_cycle_guard(): void
    {
        $plan = $this->createPlan(['reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY]);
        $user = $this->createUser([
            'plan_id' => $plan->id,
            'expired_at' => time() + 90 * 86400,
            'u' => 123456,
            'd' => 654321,
            'last_reset_at' => time() - 40 * 86400,
            'next_reset_at' => time() - 3600,
        ]);

        $stats = app(TrafficResetService::class)->resetOverdueMonthlyUsers();
        $this->assertGreaterThanOrEqual(1, $stats['total_reset']);
        $this->assertSame(0, (int) $user->fresh()->u);

        // Self/cyclic invite commission must never loop or payout <= 0 commission.
        admin_setting([
            'commission_distribution_enable' => 1,
            'commission_distribution_l1' => 50,
            'commission_distribution_l2' => 30,
            'commission_distribution_l3' => 20,
        ]);
        $inviterA = $this->createUser(['commission_balance' => 0]);
        $inviterB = $this->createUser(['invite_user_id' => $inviterA->id, 'commission_balance' => 0]);
        $inviterA->update(['invite_user_id' => $inviterB->id]);
        $buyer = $this->createUser(['invite_user_id' => $inviterA->id]);

        $zeroOrder = Order::create([
            'user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'invite_user_id' => $inviterA->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 0,
            'commission_balance' => 0,
            'commission_status' => 1,
            'status' => Order::STATUS_COMPLETED,
        ]);
        $cycleOrder = Order::create([
            'user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'invite_user_id' => $inviterA->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 1000,
            'commission_balance' => 1000,
            'commission_status' => 1,
            'status' => Order::STATUS_COMPLETED,
        ]);
        $this->artisan('check:commission')->assertExitCode(0);
        $this->assertSame(2, (int) $zeroOrder->fresh()->commission_status);
        $this->assertSame(2, (int) $cycleOrder->fresh()->commission_status);
        $this->assertSame(500, (int) $inviterA->fresh()->commission_balance);
        $this->assertSame(300, (int) $inviterB->fresh()->commission_balance);
    }

    public function test_horizon_gate_and_admin_validation_hardening(): void
    {
        $admin = $this->createUser(['is_admin' => 1, 'banned' => 0]);
        $bannedAdmin = $this->createUser(['is_admin' => 1, 'banned' => 1]);
        $normalUser = $this->createUser(['is_admin' => 0, 'banned' => 0]);

        $this->assertTrue(Gate::forUser($admin)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($bannedAdmin)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($normalUser)->allows('viewHorizon'));

        // HtmlSanitizer keeps ordinary text with '=' while stripping XSS vectors.
        $clean = HtmlSanitizer::sanitize('Keep online=true and one=1 <img src="x" onerror="alert(1)"> [click](javascript:alert(1))');
        $this->assertStringContainsString('online=true and one=1', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);

        // Admin validation regressions.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v2/admin/mail/template/save', ['content' => 'hello'])
            ->assertStatus(422);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v2/admin/config/setTelegramWebhook', ['telegram_bot_token' => ''])
            ->assertStatus(422);

        // Plan partial update preserves existing prices when prices omitted.
        $plan = $this->createPlan(['prices' => ['monthly' => 1500]]);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v2/admin/plan/save', ['id' => $plan->id, 'name' => 'Renamed Plan', 'transfer_enable' => 10])
            ->assertStatus(200);
        $this->assertSame(['monthly' => 1500], $plan->fresh()->prices);

        // Clearing plan_id on user also clears group_id.
        $group = ServerGroup::forceCreate(['name' => 'G1']);
        $target = $this->createUser(['plan_id' => $plan->id, 'group_id' => $group->id]);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v2/admin/user/update', ['id' => $target->id, 'plan_id' => null])
            ->assertStatus(200);
        $this->assertNull($target->fresh()->plan_id);
        $this->assertNull($target->fresh()->group_id);
    }

    public function test_auth_locale_email_backoff_and_telegram_hardening(): void
    {
        $loginRules = (new AuthLogin())->rules();
        $longPass = str_repeat('a', 500);
        $this->assertFalse(Validator::make(['email' => 'u@example.test', 'password' => $longPass], $loginRules)->fails());
        $this->assertTrue(Validator::make(['email' => 'u@example.test', 'password' => str_repeat('a', 1025)], $loginRules)->fails());

        // Strict locale allowlist rejects traversal/arbitrary values.
        App::setLocale('en-US');
        $mw = new Language();
        $req = Request::create('/', 'GET');
        $req->headers->set('content-language', '../../etc/passwd');
        $mw->handle($req, fn ($r) => response('ok'));
        $this->assertSame('en-US', App::getLocale());

        // Email backoff classifications.
        $this->assertNull(SendEmailJob::resolveRetryDelay('550 5.1.1 User unknown', 'remindTraffic', 1));
        $this->assertNull(SendEmailJob::resolveRetryDelay('553 Requested action not taken', 'remindTraffic', 1));
        $this->assertSame(1200, SendEmailJob::resolveRetryDelay('554 5.7.1 Too many messages', 'remindTraffic', 1));
        $this->assertSame(40, SendEmailJob::resolveRetryDelay('421 Service not available', 'remindTraffic', 2));
        $this->assertLessThanOrEqual(30, SendEmailJob::resolveRetryDelay('554 5.7.1 rate limited', 'verify', 1));

        // Telegram markdown preserves code spans and avoids double-escaping \_.
        $escaped = TelegramService::escapeMarkdownPreservingCodeSpans('Email user_name\\_1 and code `my_code_span`');
        $this->assertSame('Email user\_name\_1 and code `my_code_span`', $escaped);
        $this->assertSame('hello\_world', Helper::escapeMarkdown('hello\_world'));

        // Explicit constructor token takes precedence over DB setting.
        admin_setting(['telegram_bot_token' => 'db-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'xbot']], 200)]);
        (new TelegramService('explicit-token'))->getMe();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'botexplicit-token/getMe'));

        // Banned admins must not receive alerts.
        $this->createUser(['is_admin' => 1, 'banned' => 1, 'telegram_id' => 999111]);
        $this->createUser(['is_admin' => 1, 'banned' => 0, 'telegram_id' => 999222]);
        (new TelegramService('explicit-token'))->sendDirectAdminAlert('Alert test', 3);
        Http::assertNotSent(fn ($r) => ($r['chat_id'] ?? null) == 999111);
        Http::assertSent(fn ($r) => ($r['chat_id'] ?? null) == 999222);
    }

    public function test_setting_fallback_and_plugin_security_hardening(): void
    {
        SettingModel::create(['name' => 'site_name', 'value' => '"XboardPlus"']);
        SettingModel::create(['name' => 'MixedKey', 'value' => '"val"']);

        $brokenCache = \Mockery::mock(CacheRepository::class);
        $brokenCache->shouldReceive('rememberForever')->once()->andThrow(new \RuntimeException('Redis down'));
        $brokenCache->shouldReceive('forget')->andThrow(new \RuntimeException('Redis down'));

        $setting = new Setting();
        $ref = new \ReflectionProperty($setting, 'cache');
        $ref->setValue($setting, $brokenCache);

        $this->assertSame('XboardPlus', $setting->get('site_name'));
        $this->assertTrue($setting->remove('MixedKey'));
        $this->assertNull(SettingModel::where('name', 'mixedkey')->first());

        // Missing plugin file never auto-deletes DB plugin record.
        $pluginRow = Plugin::create([
            'code' => 'non_existent_plugin',
            'name' => 'Missing',
            'version' => '1.0.0',
            'type' => 'feature',
            'is_enabled' => true,
            'config' => json_encode(['flag' => true]),
        ]);
        $pm = app(PluginManager::class);
        try {
            $pm->enable('non_existent_plugin');
            $this->fail('Expected missing plugin exception');
        } catch (\Throwable) {
            // expected
        }
        $this->assertNotNull(Plugin::whereKey($pluginRow->id)->first());

        // Zip-Slip upload rejection + PluginConfigService partial merge & type casting.
        $zipPath = tempnam(sys_get_temp_dir(), 'zipslip_') . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE));
        $zip->addFromString('../evil.php', '<?php');
        $zip->close();

        $uploaded = new UploadedFile($zipPath, 'evil.zip', 'application/zip', null, true);
        try {
            $pm->upload($uploaded);
            $this->fail('Expected Zip-Slip upload exception');
        } catch (\Exception $e) {
            $this->assertStringContainsString('traversal', $e->getMessage());
        } finally {
            @unlink($zipPath);
        }

        $this->assertTrue(PluginConfigService::castValueByType('boolean', 'false') === false);
        $this->assertSame(42, PluginConfigService::castValueByType('integer', '42'));
        $this->assertSame(['a' => 1], PluginConfigService::castValueByType('json', '{"a":1}'));
    }

    public function test_singbox_sniff_upgrade_and_quantumultx_null_network(): void
    {
        $user = $this->createUser();
        $servers = [
            [
                'id' => 1,
                'name' => 'VlessNullNet',
                'type' => Server::TYPE_VLESS,
                'host' => 'node.example.test',
                'port' => 443,
                'server_port' => 443,
                'password' => $user->uuid,
                'rate' => 1,
                'protocol_settings' => ['tls' => 0, 'network' => null],
            ],
            [
                'id' => 2,
                'name' => 'VlessGrpc',
                'type' => Server::TYPE_VLESS,
                'host' => 'grpc.example.test',
                'port' => 443,
                'server_port' => 443,
                'password' => $user->uuid,
                'rate' => 1,
                'protocol_settings' => ['tls' => 1, 'network' => 'grpc'],
            ],
        ];

        $qx = new QuantumultX($user->toArray(), $servers, 'Quantumult%20X', '1.4.0');
        $qxDecoded = base64_decode((string) $qx->handle()->getContent(), true);
        $this->assertStringContainsString('VlessNullNet', $qxDecoded);
        $this->assertStringNotContainsString('VlessGrpc', $qxDecoded);

        $sb = new SingBox($user->toArray(), [[
            'id' => 3,
            'name' => 'SS-1',
            'type' => Server::TYPE_SHADOWSOCKS,
            'host' => 'ss.example.test',
            'port' => 8388,
            'server_port' => 8388,
            'password' => 'pass',
            'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ]], 'sing-box', '1.11.4');
        $sbConfig = json_decode((string) $sb->handle()->getContent(), true);
        foreach ($sbConfig['inbounds'] as $inbound) {
            $this->assertArrayNotHasKey('sniff', $inbound);
            $this->assertArrayNotHasKey('sniff_override_destination', $inbound);
        }
        $this->assertSame(['action' => 'sniff'], $sbConfig['route']['rules'][0]);
        $sniffRules = array_values(array_filter($sbConfig['route']['rules'], fn ($r) => ($r['action'] ?? null) === 'sniff'));
        $this->assertCount(1, $sniffRules);
    }

    public function test_device_state_pipeline_ttl_and_legacy_snat_vs_proxy_v2_parent(): void
    {
        $this->assertSame(120, DeviceStateService::TTL);

        $now = time();
        Redis::shouldReceive('pipeline')->once()->andReturnUsing(function ($callback) use ($now) {
            $pipe = \Mockery::mock();
            $pipe->shouldReceive('hgetall')->with('user_devices:10')->once();
            $callback($pipe);
            return [['1:1.1.1.1' => $now - 30, '1:2.2.2.2' => $now - 200]];
        });
        $devices = (new DeviceStateService())->getUsersDevices([10]);
        $this->assertSame([10 => ['1.1.1.1']], $devices);

        $group = ServerGroup::forceCreate(['name' => 'RelayGroup']);
        $user = $this->createUser(['group_id' => $group->id, 'device_limit' => 3, 'expired_at' => time() + 86400]);

        $snatParent = Server::create([
            'name' => 'SNAT Parent',
            'type' => Server::TYPE_VMESS,
            'host' => '198.51.100.1',
            'port' => 10001,
            'server_port' => 10001,
            'rate' => 1,
            'group_ids' => [(string) $group->id],
            'show' => false,
            'enabled' => true,
            'protocol_settings' => ['accept_proxy_protocol' => false],
        ]);
        Server::create([
            'name' => 'SNAT Relay Child',
            'type' => Server::TYPE_VMESS,
            'host' => '203.0.113.5',
            'port' => 20001,
            'server_port' => 10001,
            'rate' => 1,
            'parent_id' => $snatParent->id,
            'group_ids' => [(string) $group->id],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [],
        ]);

        $proxyV2Parent = Server::create([
            'name' => 'PROXY v2 Parent',
            'type' => Server::TYPE_VLESS,
            'host' => '198.51.100.2',
            'port' => 10002,
            'server_port' => 10002,
            'rate' => 1,
            'group_ids' => [(string) $group->id],
            'show' => false,
            'enabled' => true,
            'protocol_settings' => ['accept_proxy_protocol' => true],
        ]);
        Server::create([
            'name' => 'PROXY v2 Child',
            'type' => Server::TYPE_VLESS,
            'host' => '203.0.113.9',
            'port' => 20002,
            'server_port' => 10002,
            'rate' => 1,
            'parent_id' => $proxyV2Parent->id,
            'group_ids' => [(string) $group->id],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [],
        ]);

        $this->assertTrue(DeviceSync::isHiddenRelayParent($snatParent));
        $this->assertFalse(DeviceSync::isHiddenRelayParent($proxyV2Parent));
        $this->assertSame(['203.0.113.5'], DeviceSync::getLegacyRelayIps());

        $snatUsers = ServerService::getAvailableUsers($snatParent);
        $this->assertSame(0, (int) $snatUsers->firstWhere('id', $user->id)->device_limit);

        $proxyUsers = ServerService::getAvailableUsers($proxyV2Parent);
        $this->assertSame(3, (int) $proxyUsers->firstWhere('id', $user->id)->device_limit);

        Cache::put(CacheKey::get('SERVER_VLESS_LAST_PUSH_AT', $proxyV2Parent->id), time(), 300);
        $this->assertTrue(DeviceSync::isServing($proxyV2Parent));
    }

    public function test_node_watch_clears_disabled_clears_grace_and_alerts_active_down(): void
    {
        Http::fake();
        admin_setting(['telegram_bot_token' => 'watch-token']);
        $this->createUser(['is_admin' => 1, 'banned' => 0, 'telegram_id' => 555666]);

        $disabledMachine = ServerMachine::create([
            'name' => 'Disabled Box',
            'token' => ServerMachine::generateToken(),
            'is_active' => false,
            'last_seen_at' => time() - 3600,
        ]);
        Cache::put(NodeWatch::MACHINE_DOWN_PREFIX . $disabledMachine->id, time(), 3600);

        $activeDown = ServerMachine::create([
            'name' => 'Active Box Down',
            'token' => ServerMachine::generateToken(),
            'is_active' => true,
            'last_seen_at' => time() - 600,
        ]);
        Server::create([
            'name' => 'Enabled Node',
            'machine_id' => $activeDown->id,
            'type' => Server::TYPE_VLESS,
            'host' => '198.51.100.44',
            'port' => 443,
            'server_port' => 443,
            'rate' => 1,
            'enabled' => true,
            'show' => true,
        ]);

        // Set horizon missing and grace window; NodeWatch must clear HORIZON_MISSING inside grace.
        Cache::put(NodeWatch::HORIZON_MISSING_KEY, 5, 600);
        NodeWatch::markHorizonRestartGrace(120);

        $mockRepo = \Mockery::mock(MasterSupervisorRepository::class);
        $mockRepo->shouldReceive('all')->andReturn([]);
        $this->app->instance(MasterSupervisorRepository::class, $mockRepo);

        $this->artisan('node:watch')->assertExitCode(0);

        $this->assertFalse(Cache::has(NodeWatch::MACHINE_DOWN_PREFIX . $disabledMachine->id));
        $this->assertTrue(Cache::has(NodeWatch::MACHINE_DOWN_PREFIX . $activeDown->id));
        $this->assertFalse(Cache::has(NodeWatch::HORIZON_MISSING_KEY));
        Http::assertSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), 'Active Box Down'));
    }

    public function test_xboardplus_branding_commands_and_theme_fallback(): void
    {
        $commands = \Illuminate\Support\Facades\Artisan::all();
        foreach (['xboardplus:install', 'xboardplus:update', 'xboardplus:rollback', 'xboardplus:statistics', 'xboard:install', 'xboard:update', 'xboard:rollback', 'xboard:statistics'] as $name) {
            $this->assertArrayHasKey($name, $commands, "Missing artisan command or alias: {$name}");
        }

        // Legacy theme setting 'Xboard' automatically falls back and updates to 'XboardPlus'.
        admin_setting(['frontend_theme' => 'Xboard', 'current_theme' => 'Xboard']);
        $this->get('/')
            ->assertOk()
            ->assertSee('/theme/XboardPlus/assets/umi.js', false);
        app(\App\Support\Setting::class)->reload();
        $this->assertSame('XboardPlus', admin_setting('frontend_theme'));
    }

    public function test_version_footer_and_decimal_progression(): void
    {
        $this->assertSame('1.0.1', app(\App\Services\UpdateService::class)->getCurrentVersion());
        $this->assertSame('1.0.2', \App\Services\UpdateService::nextVersion('1.0.1'));
        $this->assertSame('1.0.9', \App\Services\UpdateService::nextVersion('1.0.8'));
        $this->assertSame('1.1.0', \App\Services\UpdateService::nextVersion('1.0.9'));
        $this->assertSame('2.0.0', \App\Services\UpdateService::nextVersion('v1.9.9'));

        $this->get('/admin')
            ->assertOk()
            ->assertSee("version: '1.0.1'", false)
            ->assertSee('?v=1.0.1', false);
    }
}
