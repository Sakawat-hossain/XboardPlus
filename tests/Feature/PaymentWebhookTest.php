<?php
namespace Tests\Feature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentWebhookTest extends TestCase
{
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
}
