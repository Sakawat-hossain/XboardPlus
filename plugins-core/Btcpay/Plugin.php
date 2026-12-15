<?php

namespace Plugin\Btcpay;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\Plugin\AbstractPlugin;
use App\Support\PaymentAmount;
use Illuminate\Support\Facades\Http;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['BTCPay'] = [
                    'name' => $this->getConfig('display_name', 'BTCPay'),
                    'icon' => $this->getConfig('icon', '₿'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'btcpay_url' => [
                'label' => 'API接口所在网址',
                'type' => 'string',
                'required' => true,
                'description' => '包含最后的斜杠，例如：https://your-btcpay.com/'
            ],
            'btcpay_storeId' => [
                'label' => 'Store ID',
                'type' => 'string',
                'required' => true,
                'description' => 'BTCPay商店标识符'
            ],
            'btcpay_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => '个人设置中的API KEY(非商店设置中的)'
            ],
            'btcpay_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook通知密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'jsonResponse' => true,
            'amount' => sprintf('%.2f', ((int) $order['total_amount']) / 100),
            'currency' => 'CNY',
            'metadata' => [
                'orderId' => $order['trade_no']
            ]
        ];

        $url = rtrim((string) $this->getConfig('btcpay_url', ''), '/')
            . '/api/v1/stores/' . rawurlencode((string) $this->getConfig('btcpay_storeId', '')) . '/invoices';
        $retRaw = $this->curlPost($url, json_encode($params));
        $ret = json_decode((string) $retRaw, true);

        if (empty($ret['checkoutLink'])) {
            throw new ApiException('error!');
        }

        return [
            'type' => 1,
            'data' => $ret['checkoutLink'],
        ];
    }

    public function notify($params): array|bool
    {
        $payload = request()->getContent();
        $secret = (string) $this->getConfig('btcpay_webhook_key', '');
        $signature = strtolower((string) request()->header('Btcpay-Sig', ''));
        if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $payload, $secret), $signature)) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return false;
        }
        if (($event['type'] ?? null) !== 'InvoiceSettled') {
            return ['ignored' => true, 'custom_result' => 'success'];
        }
        if (empty($event['invoiceId']) || ($event['storeId'] ?? null) !== $this->getConfig('btcpay_storeId')) {
            return false;
        }

        $url = rtrim((string) $this->getConfig('btcpay_url', ''), '/') . '/api/v1/stores/'
            . rawurlencode((string) $this->getConfig('btcpay_storeId', '')) . '/invoices/' . rawurlencode((string) $event['invoiceId']);
        $invoice = Http::withToken((string) $this->getConfig('btcpay_api_key', ''), 'token')
            ->timeout(15)
            ->withoutRedirecting()
            ->get($url)
            ->throw()
            ->json();

        if (($invoice['status'] ?? null) !== 'Settled'
            || ($invoice['currency'] ?? null) !== 'CNY'
            || empty($invoice['metadata']['orderId'])
            || !is_scalar($invoice['amount'] ?? null)) {
            return false;
        }

        return [
            'trade_no' => (string) $invoice['metadata']['orderId'],
            'callback_no' => (string) $event['invoiceId'],
            'total_amount' => PaymentAmount::minorUnits($invoice['amount']),
        ];
    }

    private function curlPost(string $url, string $body): string
    {
        $ch = curl_init();
        try {
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_HEADER, false);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: token ' . $this->getConfig('btcpay_api_key'),
                'Content-Type: application/json',
            ]);
            $result = curl_exec($ch);
            if ($result === false) {
                throw new ApiException('Payment gateway request failed: ' . curl_error($ch));
            }
            return (string) $result;
        } finally {
            curl_close($ch);
        }
    }
}
