<?php

namespace Plugin\AlipayF2f;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\Plugin\AbstractPlugin;
use App\Support\PaymentAmount;
use Illuminate\Support\Facades\Log;
use Plugin\AlipayF2f\library\AlipayF2F;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['AlipayF2F'] = [
                    'name' => $this->getConfig('display_name', '支付宝当面付'),
                    'icon' => $this->getConfig('icon', '💙'),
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
            'app_id' => [
                'label' => '支付宝APPID',
                'type' => 'string',
                'required' => true,
                'description' => '支付宝开放平台应用的APPID'
            ],
            'private_key' => [
                'label' => '支付宝私钥',
                'type' => 'text',
                'required' => true,
                'description' => '应用私钥，用于签名'
            ],
            'public_key' => [
                'label' => '支付宝公钥',
                'type' => 'text',
                'required' => true,
                'description' => '支付宝公钥，用于验签'
            ],
            'product_name' => [
                'label' => '自定义商品名称',
                'type' => 'string',
                'description' => '将会体现在支付宝账单中'
            ]
        ];
    }

    public function pay($order): array
    {
        try {
            $gateway = new AlipayF2F();
            $gateway->setMethod('alipay.trade.precreate');
            $gateway->setAppId((string) $this->getConfig('app_id', ''));
            $gateway->setPrivateKey((string) $this->getConfig('private_key', ''));
            $gateway->setAlipayPublicKey((string) $this->getConfig('public_key', ''));
            $gateway->setNotifyUrl((string) $order['notify_url']);
            $gateway->setBizContent([
                'subject' => $this->getConfig('product_name') ?: (admin_setting('app_name', 'XboardPlus') . ' - 订阅'),
                'out_trade_no' => $order['trade_no'],
                'total_amount' => sprintf('%.2f', ((int) $order['total_amount']) / 100),
            ]);
            $gateway->send();
            return [
                'type' => 0,
                'data' => $gateway->getQrCodeUrl(),
            ];
        } catch (\Throwable $e) {
            Log::error($e);
            throw new ApiException($e->getMessage());
        }
    }

    public function notify($params): array|bool
    {
        if (!is_array($params)) {
            return false;
        }
        if ((string) ($params['app_id'] ?? '') !== (string) $this->getConfig('app_id', '')) {
            return false;
        }

        $gateway = new AlipayF2F();
        $gateway->setAppId((string) $this->getConfig('app_id', ''));
        $gateway->setPrivateKey((string) $this->getConfig('private_key', ''));
        $gateway->setAlipayPublicKey((string) $this->getConfig('public_key', ''));

        try {
            if (!$gateway->verify($params)) {
                return false;
            }
            if (($params['trade_status'] ?? null) !== 'TRADE_SUCCESS') {
                return ['ignored' => true, 'custom_result' => 'success'];
            }
            $outTradeNo = $params['out_trade_no'] ?? null;
            $tradeNo = $params['trade_no'] ?? null;
            if (!is_string($outTradeNo) || $outTradeNo === '' || !is_string($tradeNo) || $tradeNo === '') {
                return false;
            }
            return [
                'trade_no' => $outTradeNo,
                'callback_no' => $tradeNo,
                'total_amount' => PaymentAmount::minorUnits($params['total_amount'] ?? null),
            ];
        } catch (\Throwable) {
            return false;
        }
    }
}
