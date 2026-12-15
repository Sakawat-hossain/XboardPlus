<?php

namespace Plugin\Epay;

use App\Contracts\PaymentInterface;
use App\Services\Plugin\AbstractPlugin;
use App\Support\PaymentAmount;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['EPay'] = [
                    'name' => $this->getConfig('display_name', '易支付'),
                    'icon' => $this->getConfig('icon', '💳'),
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
            'url' => [
                'label' => '支付网关地址',
                'type' => 'string',
                'required' => true,
                'description' => '请填写完整的支付网关地址，包括协议（http或https）'
            ],
            'pid' => [
                'label' => '商户ID',
                'type' => 'string',
                'description' => '请填写商户ID',
                'required' => true
            ],
            'key' => [
                'label' => '通信密钥',
                'type' => 'string',
                'required' => true,
                'description' => '请填写通信密钥'
            ],
            'type' => [
                'label' => '支付类型',
                'type' => 'string',
                'description' => '支付类型，如: alipay, wxpay, qqpay 等，可自定义'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'money' => sprintf('%.2f', ((int) $order['total_amount']) / 100),
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => (string) $this->getConfig('pid', ''),
        ];

        if ($paymentType = $this->getConfig('type')) {
            $params['type'] = (string) $paymentType;
        }

        $params['sign'] = md5($this->buildSignString($params) . (string) $this->getConfig('key', ''));
        $params['sign_type'] = 'MD5';

        return [
            'type' => 1,
            'data' => rtrim((string) $this->getConfig('url', ''), '/') . '/submit.php?' . http_build_query($params),
        ];
    }

    public function notify($params): array|bool
    {
        if (!is_array($params)) {
            return false;
        }

        $signType = strtoupper((string) ($params['sign_type'] ?? 'MD5'));
        $sign = $params['sign'] ?? null;
        $secret = (string) $this->getConfig('key', '');
        if ($secret === '' || $signType !== 'MD5' || !is_string($sign) || $sign === '') {
            return false;
        }

        $signParams = $this->filterSignParams($params);
        $expectedSign = md5($this->buildSignString($signParams) . $secret);
        if (!hash_equals($expectedSign, strtolower($sign))) {
            return false;
        }

        if ((string) ($params['pid'] ?? '') !== (string) $this->getConfig('pid', '')) {
            return false;
        }

        $status = (string) ($params['trade_status'] ?? '');
        if ($status !== 'TRADE_SUCCESS') {
            return ['ignored' => true, 'custom_result' => 'success'];
        }

        $outTradeNo = $params['out_trade_no'] ?? null;
        $tradeNo = $params['trade_no'] ?? null;
        if (!is_string($outTradeNo) || $outTradeNo === '' || !is_string($tradeNo) || $tradeNo === '') {
            return false;
        }

        try {
            $amount = PaymentAmount::minorUnits($params['money'] ?? null);
        } catch (\Throwable) {
            return false;
        }

        return [
            'trade_no' => $outTradeNo,
            'callback_no' => $tradeNo,
            'total_amount' => $amount,
        ];
    }

    private function filterSignParams(array $params): array
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            if ($key === 'sign' || $key === 'sign_type' || $value === null || $value === '') {
                continue;
            }
            if (!is_scalar($value)) {
                continue;
            }
            $filtered[$key] = is_float($value) ? sprintf('%.2f', $value) : (string) $value;
        }
        return $filtered;
    }

    private function buildSignString(array $params): string
    {
        $filtered = $this->filterSignParams($params);
        ksort($filtered);
        $pairs = [];
        foreach ($filtered as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        return implode('&', $pairs);
    }
}
