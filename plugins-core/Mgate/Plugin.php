<?php

namespace Plugin\Mgate;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\Plugin\AbstractPlugin;
use App\Support\PaymentAmount;
use Curl\Curl;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['MGate'] = [
                    'name' => $this->getConfig('display_name', 'MGate'),
                    'icon' => $this->getConfig('icon', '🏛️'),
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
            'mgate_notify_status_field' => ['label' => 'Verified callback status field', 'type' => 'string', 'required' => true],
            'mgate_notify_success_value' => ['label' => 'Verified successful callback value', 'type' => 'string', 'required' => true],
            'mgate_url' => [
                'label' => 'API地址',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate支付网关API地址'
            ],
            'mgate_app_id' => [
                'label' => 'APP ID',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用标识符'
            ],
            'mgate_app_secret' => [
                'label' => 'App Secret',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用密钥'
            ],
            'mgate_source_currency' => [
                'label' => '源货币',
                'type' => 'string',
                'required' => true,
                'description' => 'Must match the provider-verified callback currency; required before enabling checkout'
            ]
        ];
    }

    public function pay($order): array
    {
        if (!$this->getConfig('mgate_notify_status_field') || (string) $this->getConfig('mgate_notify_success_value', '') === '' || !$this->getConfig('mgate_source_currency')) {
            throw new ApiException('Configure the provider-verified MGate callback status and currency before enabling checkout');
        }

        $params = [
            'out_trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url'],
            'source_currency' => $this->getConfig('mgate_source_currency'),
            'app_id' => $this->getConfig('mgate_app_id'),
        ];

        ksort($params);
        $params['sign'] = md5(http_build_query($params) . (string) $this->getConfig('mgate_app_secret', ''));

        $curl = new Curl();
        try {
            $curl->setUserAgent('MGate');
            $curl->setOpt(CURLOPT_SSL_VERIFYPEER, 1);
            $curl->setOpt(CURLOPT_SSL_VERIFYHOST, 2);
            $curl->setOpt(CURLOPT_CONNECTTIMEOUT, 10);
            $curl->setOpt(CURLOPT_TIMEOUT, 20);
            $curl->post(rtrim((string) $this->getConfig('mgate_url', ''), '/') . '/v1/gateway/fetch', http_build_query($params));
            $result = $curl->response;

            if (!$result) {
                throw new ApiException('网络异常');
            }

            if ($curl->error) {
                if (isset($result->errors)) {
                    $errors = (array) $result->errors;
                    throw new ApiException($errors[array_keys($errors)[0]][0]);
                }
                if (isset($result->message)) {
                    throw new ApiException($result->message);
                }
                throw new ApiException('未知错误');
            }
        } finally {
            $curl->close();
        }

        if (!isset($result->data->trade_no, $result->data->pay_url)) {
            throw new ApiException('接口请求失败');
        }

        return [
            'type' => 1,
            'data' => $result->data->pay_url,
        ];
    }

    public function notify($params): array|bool
    {
        if (!is_array($params) || !is_string($params['sign'] ?? null) || $params['sign'] === '') {
            return false;
        }

        $sign = strtolower($params['sign']);
        $secret = (string) $this->getConfig('mgate_app_secret', '');
        if ($secret === '') {
            return false;
        }

        $signParams = [];
        foreach ($params as $key => $value) {
            if ($key === 'sign' || $value === null || $value === '' || !is_scalar($value)) {
                continue;
            }
            $signParams[$key] = is_float($value) ? (string) $value : $value;
        }
        ksort($signParams);

        if (!hash_equals(md5(http_build_query($signParams) . $secret), $sign)) {
            return false;
        }

        $statusField = $this->getConfig('mgate_notify_status_field');
        $successValue = $this->getConfig('mgate_notify_success_value');
        $currency = $this->getConfig('mgate_source_currency');
        if (!is_string($statusField) || $statusField === '' || !is_scalar($successValue)
            || (string) $successValue === '' || !is_string($currency) || $currency === ''
            || ($params['app_id'] ?? null) !== $this->getConfig('mgate_app_id')
            || ($params['source_currency'] ?? null) !== $currency) {
            return false;
        }

        if (!isset($params[$statusField]) || !is_scalar($params[$statusField])
            || (string) $params[$statusField] !== (string) $successValue) {
            return ['ignored' => true, 'custom_result' => 'success'];
        }

        if (!is_string($params['out_trade_no'] ?? null) || $params['out_trade_no'] === ''
            || !is_string($params['trade_no'] ?? null) || $params['trade_no'] === '') {
            return false;
        }

        try {
            $amount = is_int($params['total_amount'] ?? null) || preg_match('/\A[0-9]{1,12}\z/', (string) ($params['total_amount'] ?? ''))
                ? (int) $params['total_amount']
                : PaymentAmount::minorUnits($params['total_amount'] ?? null);
        } catch (\Throwable) {
            return false;
        }

        return [
            'trade_no' => $params['out_trade_no'],
            'callback_no' => $params['trade_no'],
            'total_amount' => $amount,
        ];
    }
}
