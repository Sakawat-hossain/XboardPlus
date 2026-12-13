<?php

namespace Plugin\CoinPayments;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['CoinPayments'] = [
                    'name' => $this->getConfig('display_name', 'CoinPayments'),
                    'icon' => $this->getConfig('icon', '💰'),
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
            'coinpayments_merchant_id' => [
                'label' => 'Merchant ID',
                'type' => 'string',
                'required' => true,
                'description' => '商户 ID，填写您在 Account Settings 中得到的 ID'
            ],
            'coinpayments_ipn_secret' => [
                'label' => 'IPN Secret',
                'type' => 'string',
                'required' => true,
                'description' => '通知密钥，填写您在 Merchant Settings 中自行设置的值'
            ],
            'coinpayments_currency' => [
                'label' => '货币代码',
                'type' => 'string',
                'required' => true,
                'description' => '填写您的货币代码（大写），建议与 Merchant Settings 中的值相同'
            ]
        ];
    }

    public function pay($order): array
    {
        $parseUrl = parse_url($order['return_url']);
        $port = isset($parseUrl['port']) ? ":{$parseUrl['port']}" : '';
        $successUrl = "{$parseUrl['scheme']}://{$parseUrl['host']}{$port}";

        $params = [
            'cmd' => '_pay_simple',
            'reset' => 1,
            'merchant' => $this->getConfig('coinpayments_merchant_id'),
            'item_name' => $order['trade_no'],
            'item_number' => $order['trade_no'],
            'want_shipping' => 0,
            'currency' => $this->getConfig('coinpayments_currency'),
            'amountf' => sprintf('%.2f', $order['total_amount'] / 100),
            'success_url' => $successUrl,
            'cancel_url' => $order['return_url'],
            'ipn_url' => $order['notify_url']
        ];

        $params_string = http_build_query($params);

        return [
            'type' => 1,
            'data' => 'https://www.coinpayments.net/index.php?' . $params_string
        ];
    }

    public function notify($params): array|bool
    {
        $raw = request()->getContent();
        $secret = trim((string) $this->getConfig('coinpayments_ipn_secret', ''));
        $signature = (string) request()->header('HMAC', '');
        if ($secret === '' || !hash_equals(hash_hmac('sha512', $raw, $secret), $signature)) {
            throw new ApiException('HMAC signature does not match', 400);
        }
        // Use only the authenticated body, never merged URL/query parameters.
        parse_str($raw, $data);
        if (($data['ipn_mode'] ?? null) !== 'hmac'
            || ($data['merchant'] ?? null) !== trim((string) $this->getConfig('coinpayments_merchant_id'))
            || ($data['currency1'] ?? null) !== $this->getConfig('coinpayments_currency')
            || !preg_match('/\A-?[0-9]+\z/', (string) ($data['status'] ?? ''))
            || !is_string($data['item_number'] ?? null) || $data['item_number'] === ''
            || !is_string($data['txn_id'] ?? null) || $data['txn_id'] === '') {
            throw new ApiException('Invalid payment notification', 400);
        }
        $amount = \App\Support\PaymentAmount::minorUnits($data['amount1'] ?? null);
        $status = (int) $data['status'];
        if ($status >= 100 || $status === 2) {
            return ['trade_no' => $data['item_number'], 'callback_no' => $data['txn_id'],
                'total_amount' => $amount, 'custom_result' => 'IPN OK'];
        }
        if ($status < 0) throw new ApiException('Payment Timed Out or Error');
        return ['ignored' => true, 'custom_result' => 'IPN OK: pending'];
    }
}
