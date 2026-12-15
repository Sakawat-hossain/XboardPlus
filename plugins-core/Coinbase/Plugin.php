<?php

namespace Plugin\Coinbase;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\Plugin\AbstractPlugin;
use App\Support\PaymentAmount;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['Coinbase'] = [
                    'name' => $this->getConfig('display_name', 'Coinbase'),
                    'icon' => $this->getConfig('icon', '🪙'),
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
            'coinbase_url' => [
                'label' => '接口地址',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API地址'
            ],
            'coinbase_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API密钥'
            ],
            'coinbase_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook签名验证密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'name' => '订阅套餐',
            'description' => '订单号 ' . $order['trade_no'],
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => sprintf('%.2f', ((int) $order['total_amount']) / 100),
                'currency' => 'CNY'
            ],
            'metadata' => [
                'outTradeNo' => $order['trade_no'],
            ],
        ];

        $retRaw = $this->curlPost((string) $this->getConfig('coinbase_url', ''), json_encode($params));
        $ret = json_decode((string) $retRaw, true);

        if (empty($ret['data']['hosted_url'])) {
            throw new ApiException('error!');
        }

        return [
            'type' => 1,
            'data' => $ret['data']['hosted_url'],
        ];
    }

    public function notify($params): array|bool
    {
        $payload = request()->getContent();
        $secret = (string) $this->getConfig('coinbase_webhook_key', '');
        $signatureHeader = strtolower((string) request()->header('X-Cc-Webhook-Signature', ''));
        if ($secret === '') {
            throw new ApiException('Webhook key is not configured', 400);
        }

        $computedSignature = hash_hmac('sha256', $payload, $secret);
        if (!hash_equals($computedSignature, $signatureHeader)) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        $jsonParam = json_decode($payload, true);
        if (!is_array($jsonParam)) {
            return false;
        }
        if (($jsonParam['event']['type'] ?? null) !== 'charge:confirmed') {
            return ['ignored' => true, 'custom_result' => 'success'];
        }

        $price = $jsonParam['event']['data']['pricing']['local'] ?? [];
        if (($price['currency'] ?? null) !== 'CNY' || !is_scalar($price['amount'] ?? null)) {
            throw new ApiException('Invalid charge currency or amount', 400);
        }

        $outTradeNo = $jsonParam['event']['data']['metadata']['outTradeNo'] ?? null;
        $payTradeNo = $jsonParam['event']['id'] ?? null;
        if (!is_string($outTradeNo) || $outTradeNo === '' || !is_string($payTradeNo) || $payTradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $outTradeNo,
            'callback_no' => $payTradeNo,
            'total_amount' => PaymentAmount::minorUnits($price['amount']),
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
                'X-CC-Api-Key: ' . $this->getConfig('coinbase_api_key'),
                'X-CC-Version: 2018-03-22',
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
