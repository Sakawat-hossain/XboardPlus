<?php
namespace Tests\Feature;
use App\Models\{Order, Plan, User, Payment, OrderCheckoutAttempt};
use App\Services\{OrderCheckoutService, OrderService, PaymentService, FirstAdminService, UpdateService};
use App\Exceptions\ApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

class RemainingWorkRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $amount = 1000): array
    {
        $plan = Plan::create(['name'=>'Checkout test','transfer_enable'=>1,'prices'=>['monthly'=>10],'reset_traffic_method'=>2]);
        $user = User::create(['email'=>'checkout@example.test','password'=>bcrypt('test-password'), 'uuid'=>(string)\Illuminate\Support\Str::uuid(),'token'=>bin2hex(random_bytes(16))]);
        $order = Order::create(['user_id'=>$user->id,'plan_id'=>$plan->id,'type'=>1,'period'=>'monthly','trade_no'=>bin2hex(random_bytes(16)),'total_amount'=>$amount,'status'=>0]);
        $payment = Payment::create(['uuid'=>bin2hex(random_bytes(16)),'payment'=>'Test','name'=>'Test','enable'=>1,'config'=>[]]);
        return [$user,$order,$payment];
    }
    private function gateway(): \Mockery\MockInterface
    {
        $mock=\Mockery::mock(PaymentService::class);
        $this->app->bind(PaymentService::class, fn () => $mock);
        return $mock;
    }
    public function test_repeated_checkout_reuses_encrypted_result(): void
    {
        [$user,$order,$payment]=$this->fixture();
        $result=['type'=>1,'data'=>'https://gateway.example.test/session-secret'];
        $this->gateway()->shouldReceive('pay')->once()->andReturn($result);
        $service=app(OrderCheckoutService::class);
        $this->assertSame($result,$service->checkout($user->id,$order->trade_no,$payment->id));
        $this->assertSame($result,$service->checkout($user->id,$order->trade_no,$payment->id));
        $this->assertStringNotContainsString('session-secret',DB::table('order_checkout_attempts')->value('result'));
    }
    public function test_checkout_supports_multi_channel_switching_and_guards_callbacks(): void
    {
        [$user,$order,$payment]=$this->fixture();
        $payment2 = Payment::create(['uuid'=>bin2hex(random_bytes(16)),'payment'=>'Test2','name'=>'Test2','enable'=>1,'config'=>[]]);
        $uninitiatedPayment = Payment::create(['uuid'=>bin2hex(random_bytes(16)),'payment'=>'Test3','name'=>'Test3','enable'=>1,'config'=>[]]);
        $this->gateway()->shouldReceive('pay')->twice()->andReturn(['type'=>1,'data'=>'session-1'], ['type'=>1,'data'=>'session-2']);
        $service=app(OrderCheckoutService::class);
        $service->checkout($user->id,$order->trade_no,$payment->id);
        $service->checkout($user->id,$order->trade_no,$payment2->id);
        $this->assertSame($order->total_amount, \App\Services\PaymentGuard::resolveExpectedAmount($order->fresh(), $payment, 'Test'));
        $this->assertSame($order->total_amount, \App\Services\PaymentGuard::resolveExpectedAmount($order->fresh(), $payment2, 'Test2'));
        $this->assertNull(\App\Services\PaymentGuard::resolveExpectedAmount($order->fresh(), $uninitiatedPayment, 'Test3'));
    }
    public function test_inflight_checkout_rejects_second_request(): void
    {
        [$user,$order,$payment]=$this->fixture();
        $service=app(OrderCheckoutService::class);
        $this->gateway()->shouldReceive('pay')->once()->andReturnUsing(function () use ($service,$user,$order,$payment) {
            try { $service->checkout($user->id,$order->trade_no,$payment->id); $this->fail('Duplicate checkout was accepted'); }
            catch (ApiException $e) { $this->assertSame(409,$e->getCode()); }
            return ['type'=>1,'data'=>'single-session'];
        });
        $this->assertSame('single-session',$service->checkout($user->id,$order->trade_no,$payment->id)['data']);
    }
    public function test_uncertain_gateway_result_is_not_retried(): void
    {
        [$user,$order,$payment]=$this->fixture();
        $this->gateway()->shouldReceive('pay')->once()->andThrow(new \RuntimeException('timeout'));
        $service=app(OrderCheckoutService::class);
        for($i=0;$i<2;$i++) {
            try { $service->checkout($user->id,$order->trade_no,$payment->id); $this->fail('Uncertain checkout accepted'); }
            catch(ApiException $e) { $this->assertSame(409,$e->getCode()); }
        }
        $this->assertSame('unknown',OrderCheckoutAttempt::firstOrFail()->state);
    }
    public function test_free_order_executes_real_fulfillment(): void
    {
        [$user,$order]=$this->fixture(0);
        $this->assertSame(['type'=>-1,'data'=>true],app(OrderCheckoutService::class)->checkout($user->id,$order->trade_no,0));
        $this->assertSame(Order::STATUS_COMPLETED,(int)$order->fresh()->status);
        $this->assertSame($order->plan_id,$user->fresh()->plan_id);
        $this->assertGreaterThan(time(),$user->fresh()->expired_at);
    }
    public function test_month_end_renewals_do_not_skip_february(): void
    {
        $method=new \ReflectionMethod(OrderService::class,'getTime');
        $service=new OrderService(new Order);
        $tz = (string) config('app.timezone', 'UTC');
        foreach ([['2027-01-31','monthly','2027-02-28'],['2028-01-31','monthly','2028-02-29'],['2028-02-29','yearly','2029-02-28'],['2027-01-31','quarterly','2027-04-30']] as [$date,$period,$expected]) {
            $input=\Carbon\Carbon::parse($date, $tz)->timestamp;
            $this->assertSame($expected,\Carbon\Carbon::createFromTimestamp($method->invoke($service,$period,$input), $tz)->toDateString());
        }
        // Preserve local wall-clock hour in configured panel timezone (e.g. Asia/Shanghai).
        $marchStart = \Carbon\Carbon::parse('2027-03-01 03:00:00', $tz)->timestamp;
        $aprilEnd = \Carbon\Carbon::createFromTimestamp($method->invoke($service, 'monthly', $marchStart), $tz);
        $this->assertSame('2027-04-01 03:00:00', $aprilEnd->format('Y-m-d H:i:s'));
    }
    public function test_first_administrator_cannot_be_created_twice(): void
    {
        $service=app(FirstAdminService::class);
        $user=$service->create('Admin@Example.test','long-test-password');
        $this->assertSame('admin@example.test',$user->email);
        $this->assertTrue((bool)$user->is_admin);
        $this->assertSame(1,(int)admin_setting('stop_register'));
        try { $service->create('second@example.test','long-test-password'); $this->fail('Second administrator created'); }
        catch(\RuntimeException $e) { $this->assertSame(1,User::count()); }
    }
    public function test_long_running_settings_can_reload_another_process_change(): void
    {
        $setting=app(\App\Support\Setting::class);
        $setting->set('server_token','old-token');
        $this->assertSame('old-token',$setting->get('server_token'));
        (new \App\Support\Setting)->set('server_token','new-token');
        $setting->reload();
        $this->assertSame('new-token',$setting->get('server_token'));
    }
    public function test_release_check_never_calls_upstream_or_executes_update(): void
    {
        Http::preventStrayRequests();
        $info=app(UpdateService::class)->checkForUpdates();
        $this->assertFalse($info['check_available']);
        $this->assertSame('manual',$info['release_channel']);
        $this->assertFalse(app(UpdateService::class)->executeUpdate()['success']);
        Http::assertNothingSent();
    }

    public function test_websocket_rejects_array_credentials_without_crashing_worker(): void
    {
        $connection=\Mockery::mock(\Workerman\Connection\TcpConnection::class);
        $connection->shouldReceive('close')->once()->with(\Mockery::on(fn($message)=>json_decode($message,true)['data']['message']==='invalid credentials'));
        $request=new \Workerman\Protocols\Http\Request("GET /?token[]=bad&node_id=1 HTTP/1.1\r\nHost: localhost\r\n\r\n");
        (new \App\WebSocket\NodeWorker('127.0.0.1',18076))->onWebSocketConnect($connection,$request);
    }

    public function test_multi_term_upgrade_surplus_preserves_future_term_and_prevents_double_spend(): void
    {
        $oldPlan = Plan::create([
            'name' => 'Basic',
            'transfer_enable' => 100,
            'prices' => ['monthly' => 10],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'show' => true,
            'sell' => true,
            'renew' => true,
        ]);
        $newPlan = Plan::create([
            'name' => 'Pro',
            'transfer_enable' => 200,
            'prices' => ['monthly' => 50],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'show' => true,
            'sell' => true,
            'renew' => true,
        ]);

        $now = time();
        $user = User::withoutEvents(fn () => User::create([
            'email' => 'surplus-multi@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $oldPlan->id,
            'transfer_enable' => 100 * 1073741824,
            'u' => 50 * 1073741824, // 50% used
            'd' => 0,
            'expired_at' => $now + 86400 * 40, // covers active term (10d left) + future prepaid term (30d)
        ]));

        // Term 1 (active: half elapsed, half left = 1000 cents -> ~50% time remaining = ~500, capped when change_order_event_id=1)
        $t1 = Order::create([
            'user_id' => $user->id,
            'plan_id' => $oldPlan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 1000,
            'term_start_at' => $now - 86400 * 10,
            'term_end_at' => $now + 86400 * 10,
            'term_net_amount' => 1000,
            'status' => Order::STATUS_COMPLETED,
        ]);
        // Term 2 (future prepaid term: starts in future -> MUST keep 100% of 1000 cents even when traffic cap enabled)
        $t2 = Order::create([
            'user_id' => $user->id,
            'plan_id' => $oldPlan->id,
            'type' => Order::TYPE_RENEWAL,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 1000,
            'term_start_at' => $now + 86400 * 10,
            'term_end_at' => $now + 86400 * 40,
            'term_net_amount' => 1000,
            'status' => Order::STATUS_COMPLETED,
        ]);

        admin_setting(['surplus_enable' => 1, 'plan_change_enable' => 1, 'change_order_event_id' => 1]);
        $upgrade = OrderService::createFromRequest($user, $newPlan, 'monthly');
        $this->assertSame(1500, (int) $upgrade->surplus_amount);
        $this->assertSame([$t1->id, $t2->id], array_map('intval', $upgrade->surplus_order_ids));
        $this->assertFalse((bool) $upgrade->surplus_review_required);

        // Completing the upgrade consumes source orders into STATUS_DISCOUNTED; a forged second upgrade fails atomically.
        $upgrade->forceFill(['status' => Order::STATUS_PROCESSING])->save();
        (new OrderService($upgrade))->open();
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $t1->fresh()->status);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $t2->fresh()->status);

        $forgedSecond = Order::create([
            'user_id' => $user->id,
            'plan_id' => $newPlan->id,
            'type' => Order::TYPE_UPGRADE,
            'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)),
            'total_amount' => 3500,
            'surplus_amount' => 1500,
            'surplus_order_ids' => [$t1->id, $t2->id],
            'status' => Order::STATUS_PROCESSING,
        ]);
        $this->expectException(ApiException::class);
        (new OrderService($forgedSecond))->open();
    }
}
