<?php
namespace Tests\Feature;
use App\Models\{Order, OrderCheckoutAttempt, Payment, PaymentLedger, Plan, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Artisan, Cache, Http};
use Tests\TestCase;

class PaymentWebhookTest extends TestCase
{
    use RefreshDatabase;
    private function requestBody(array $event, string $header, string $prefix = ''): void
    {
        $body = " \n" . json_encode($event) . "\n";
        $request = Request::create('/callback', 'POST', [], [], [], [], $body);
        $request->headers->set($header, $prefix . hash_hmac('sha256', $body, 'test-secret'));
        $this->app->instance('request', $request);
    }

    public function test_btcpay_requires_settled_invoice_and_returns_amount(): void
    {
        require_once base_path('plugins-core/Btcpay/Plugin.php');
        $plugin = new \Plugin\Btcpay\Plugin('btcpay');
        $plugin->setConfig(['btcpay_webhook_key' => 'test-secret', 'btcpay_storeId' => 'store', 'btcpay_url' => 'https://payments.example.test/', 'btcpay_api_key' => 'test-api']);
        Http::preventStrayRequests();
        Http::fake(['payments.example.test/*' => Http::sequence()->push(['status' => 'Settled', 'currency' => 'CNY', 'amount' => '12.34', 'metadata' => ['orderId' => 'order']])->push(['status' => 'Processing'])]);
        $this->requestBody(['type' => 'InvoiceCreated', 'storeId' => 'store', 'invoiceId' => 'invoice'], 'btcpay-sig', 'sha256=');
        $this->assertSame(['ignored' => true, 'custom_result' => 'success'], $plugin->notify([]));
        Http::assertNothingSent();
        $this->requestBody(['type' => 'InvoiceSettled', 'storeId' => 'store', 'invoiceId' => 'invoice'], 'btcpay-sig', 'sha256=');
        $this->assertSame(['trade_no' => 'order', 'callback_no' => 'invoice', 'total_amount' => 1234], $plugin->notify([]));
        $this->assertFalse($plugin->notify([]));
    }

    public function test_coinbase_checks_raw_signature_and_confirmed_event(): void
    {
        require_once base_path('plugins-core/Coinbase/Plugin.php');
        $plugin = new \Plugin\Coinbase\Plugin('coinbase');
        $plugin->setConfig(['coinbase_webhook_key' => 'test-secret']);
        $event = ['event' => ['type' => 'charge:confirmed', 'id' => 'event', 'data' => ['metadata' => ['outTradeNo' => 'order'], 'pricing' => ['local' => ['currency' => 'CNY', 'amount' => '12.34']]]]];
        $this->requestBody($event, 'x-cc-webhook-signature');
        $this->assertSame(1234, $plugin->notify([])['total_amount']);
        $event['event']['type'] = 'charge:created';
        $this->requestBody($event, 'x-cc-webhook-signature');
        $this->assertSame(['ignored' => true, 'custom_result' => 'success'], $plugin->notify([]));
    }

    private function coinPayments(string $status = '100', string $currency = 'CNY'): object
    {
        require_once base_path('plugins-core/CoinPayments/Plugin.php');
        $plugin=new \Plugin\CoinPayments\Plugin('coinpayments');
        $plugin->setConfig(['coinpayments_ipn_secret'=>'test-secret','coinpayments_merchant_id'=>'merchant','coinpayments_currency'=>'CNY']);
        $body='txn_id=tx%2Btest&item_number=order&ipn_mode=hmac&merchant=merchant&currency1='.$currency.'&amount1=12.34000000&status='.$status;
        $request=Request::create('/callback?amount1=0.01','POST',[],[],[],[],$body);
        $request->headers->set('hmac',hash_hmac('sha512',$body,'test-secret'));
        $this->app->instance('request',$request);
        return $plugin;
    }
    public function test_coinpayments_verifies_exact_body_and_original_amount(): void
    {
        $plugin=$this->coinPayments();
        $result=$plugin->notify(['amount1'=>'0.01']);
        $this->assertSame(1234,$result['total_amount']);
        $this->assertSame('tx+test',$result['callback_no']);
    }
    public function test_coinpayments_pending_is_acknowledged_without_fulfillment(): void
    {
        $this->assertTrue($this->coinPayments('0')->notify([])['ignored']);
    }
    public function test_coinpayments_rejects_wrong_currency(): void
    {
        $plugin=$this->coinPayments('100','USD');
        $this->expectException(\App\Exceptions\ApiException::class);
        $plugin->notify([]);
    }
    public function test_coinpayments_rejects_tampered_signature(): void
    {
        $plugin=$this->coinPayments();
        request()->headers->set('HMAC',str_repeat('0',128));
        $this->expectException(\App\Exceptions\ApiException::class);
        $plugin->notify([]);
    }
    public function test_mgate_requires_verified_contract_and_success_status(): void
    {
        require_once base_path('plugins-core/Mgate/Plugin.php');
        $plugin=new \Plugin\Mgate\Plugin('mgate');
        $config=['mgate_app_secret'=>'test-secret','mgate_app_id'=>'app','mgate_source_currency'=>'CNY','mgate_notify_status_field'=>'payment_state','mgate_notify_success_value'=>'settled'];
        $plugin->setConfig($config);
        $data=['app_id'=>'app','source_currency'=>'CNY','payment_state'=>'settled','out_trade_no'=>'order','trade_no'=>'gateway','total_amount'=>'1234'];
        $sign=function($data){ksort($data);$data['sign']=md5(http_build_query($data).'test-secret');return $data;};
        $this->assertSame(1234,$plugin->notify($sign($data))['total_amount']);
        $data['payment_state']='pending';
        $this->assertSame(['ignored' => true, 'custom_result' => 'success'], $plugin->notify($sign($data)));
        unset($config['mgate_notify_status_field']); $plugin->setConfig($config);
        $data['payment_state']='settled';
        $this->assertFalse($plugin->notify($sign($data)));
    }
    public function test_amount_parser_does_not_round_up_partial_minor_units(): void
    {
        $this->assertSame(1234,\App\Support\PaymentAmount::minorUnits('12.340000'));
        $this->expectException(\InvalidArgumentException::class);
        \App\Support\PaymentAmount::minorUnits('12.339999');
    }

    public function test_mgate_cannot_start_payment_without_verified_callback_contract(): void
    {
        require_once base_path('plugins-core/Mgate/Plugin.php');
        $plugin=new \Plugin\Mgate\Plugin('mgate');
        $plugin->setConfig(['mgate_app_secret'=>'test-secret']);
        $this->expectException(\App\Exceptions\ApiException::class);
        $plugin->pay([]);
    }

    public function test_late_cancelled_webhook_credits_balance_once_and_flags_second_payment_for_reconciliation(): void
    {
        $inviter = User::withoutEvents(fn () => User::create([
            'email' => 'inviter@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
        ]));
        $user = User::withoutEvents(fn () => User::create([
            'email' => 'payer@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'invite_user_id' => $inviter->id,
            'balance' => 0,
        ]));
        $plan = Plan::create([
            'name' => 'Webhook Plan',
            'transfer_enable' => 10,
            'prices' => ['monthly' => 10],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);
        \App\Models\Plugin::updateOrCreate(
            ['code' => 'epay'],
            [
                'name' => 'EPay',
                'version' => '1.0.0',
                'type' => \App\Models\Plugin::TYPE_PAYMENT,
                'is_enabled' => true,
                'config' => json_encode([]),
            ]
        );
        app(\App\Services\Plugin\PluginManager::class)->initializeEnabledPlugins();

        $payment = Payment::create([
            'uuid' => bin2hex(random_bytes(16)),
            'payment' => 'EPay',
            'name' => 'EPay Test',
            'enable' => 1,
            'config' => ['url' => 'https://epay.example.test', 'pid' => '1000', 'key' => 'test-secret'],
        ]);
        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'trade_no' => 'TRD' . bin2hex(random_bytes(8)),
            'total_amount' => 1000,
            'invite_user_id' => $inviter->id,
            'commission_balance' => 100,
            'commission_status' => 1,
            'status' => Order::STATUS_CANCELLED,
        ]);
        OrderCheckoutAttempt::create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'expected_amount' => 1000,
            'state' => 'ready',
        ]);

        // Flush cache to verify DB OrderCheckoutAttempt fallback inside PaymentGuard.
        Cache::flush();

        $signEpay = function (string $gatewayTradeNo) use ($order): array {
            $data = [
                'pid' => '1000',
                'out_trade_no' => $order->trade_no,
                'trade_no' => $gatewayTradeNo,
                'money' => '10.00',
                'trade_status' => 'TRADE_SUCCESS',
            ];
            ksort($data);
            $data['sign'] = md5(urldecode(http_build_query($data)) . 'test-secret');
            $data['sign_type'] = 'MD5';
            return $data;
        };

        $url = '/api/v1/guest/payment/notify/EPay/' . $payment->uuid;

        // 1. Late webhook on cancelled order triggers single balance credit + PaymentLedger row.
        $this->post($url, $signEpay('GW-CALLBACK-1'))->assertOk()->assertSee('success');
        $this->assertSame(1000, (int) $user->fresh()->balance);
        $this->assertSame('GW-CALLBACK-1', $order->fresh()->callback_no);
        $this->assertSame(1, PaymentLedger::where('order_id', $order->id)->count());

        // 2. Duplicate replay of exact same callback_no is idempotent (records one DUPLICATE_IGNORED row, no second credit or reconciliation flag).
        $this->post($url, $signEpay('GW-CALLBACK-1'))->assertOk()->assertSee('success');
        $this->assertSame(1000, (int) $user->fresh()->balance);
        $this->assertSame(2, PaymentLedger::where('order_id', $order->id)->count());
        $this->assertSame(1, PaymentLedger::where('order_id', $order->id)->where('outcome', PaymentLedger::OUTCOME_LATE_BALANCE_CREDIT)->count());
        $this->assertSame(1, PaymentLedger::where('order_id', $order->id)->where('outcome', PaymentLedger::OUTCOME_DUPLICATE_IGNORED)->count());

        // 3rd replay of exact same callback_no produces no extra ledger row.
        $this->post($url, $signEpay('GW-CALLBACK-1'))->assertOk()->assertSee('success');
        $this->assertSame(2, PaymentLedger::where('order_id', $order->id)->count());

        // 3. Second distinct real callback on terminal order is recorded for reconciliation instead of silent drop.
        $this->post($url, $signEpay('GW-CALLBACK-2'))->assertOk()->assertSee('success');
        $this->assertSame(1000, (int) $user->fresh()->balance);
        $this->assertSame(3, PaymentLedger::where('order_id', $order->id)->count());
        $reconRow = PaymentLedger::where('callback_no', 'GW-CALLBACK-2')->firstOrFail();
        $this->assertSame(PaymentLedger::OUTCOME_RECONCILIATION_REQUIRED, $reconRow->outcome);
        $this->assertSame(PaymentLedger::RECON_PENDING, $reconRow->reconciliation_status);

        // 4. Commission payout MUST NOT run on cancelled orders even when commission_status == 1.
        $this->assertSame(0, Artisan::call('check:commission'));
        $this->assertSame(0, (int) $inviter->fresh()->commission_balance);
        $this->assertSame(1, (int) $order->fresh()->commission_status);
    }
}
