<?php

namespace Plugin\AlipayF2f\library;

use Illuminate\Support\Facades\Http;

class AlipayF2F
{
    private $appId;
    private $privateKey;
    private $alipayPublicKey;
    private $signType = 'RSA2';
    public $bizContent;
    public $method;
    public $notifyUrl;
    public $response;

    public function verify($data): bool
    {
        if (is_string($data)) {
            parse_str($data, $data);
        }
        if (!is_array($data)) {
            return false;
        }

        $sign = $data['sign'] ?? null;
        if (!is_string($sign) || $sign === '') {
            return false;
        }

        $signType = strtoupper((string) ($data['sign_type'] ?? $this->signType));
        if (!in_array($signType, ['RSA', 'RSA2'], true)) {
            return false;
        }

        unset($data['sign'], $data['sign_type']);
        $payload = $this->buildQuery($data);
        if ($payload === '') {
            return false;
        }

        $pem = $this->formatPublicKey((string) $this->alipayPublicKey);
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey === false) {
            return false;
        }

        $algo = $signType === 'RSA2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
        $decodedSign = base64_decode($sign, true);
        if ($decodedSign === false) {
            return false;
        }

        return openssl_verify($payload, $decodedSign, $publicKey, $algo) === 1;
    }

    public function setBizContent($bizContent = []): void
    {
        $this->bizContent = json_encode($bizContent, JSON_UNESCAPED_UNICODE);
    }

    public function setMethod($method): void
    {
        $this->method = $method;
    }

    public function setAppId($appId): void
    {
        $this->appId = $appId;
    }

    public function setPrivateKey($privateKey): void
    {
        $this->privateKey = $privateKey;
    }

    public function setAlipayPublicKey($alipayPublicKey): void
    {
        $this->alipayPublicKey = $alipayPublicKey;
    }

    public function setNotifyUrl($url): void
    {
        $this->notifyUrl = $url;
    }

    public function send(): void
    {
        $response = Http::timeout(15)->get('https://openapi.alipay.com/gateway.do', $this->buildParam())->json();
        $resKey = str_replace('.', '_', (string) $this->method) . '_response';
        if (!isset($response[$resKey])) {
            throw new \Exception('从支付宝请求失败');
        }
        $response = $response[$resKey];
        if (($response['msg'] ?? '') !== 'Success') {
            throw new \Exception($response['sub_msg'] ?? $response['msg'] ?? '支付宝返回错误');
        }
        $this->response = $response;
    }

    public function getQrCodeUrl()
    {
        $response = $this->response;
        if (!isset($response['qr_code'])) {
            throw new \Exception('获取付款二维码失败');
        }
        return $response['qr_code'];
    }

    public function getResponse()
    {
        return $this->response;
    }

    public function buildParam(): array
    {
        $params = [
            'app_id' => $this->appId,
            'method' => $this->method,
            'charset' => 'UTF-8',
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'biz_content' => $this->bizContent,
            'version' => '1.0',
            '_input_charset' => 'UTF-8',
        ];
        if ($this->notifyUrl) {
            $params['notify_url'] = $this->notifyUrl;
        }
        ksort($params);
        $params['sign'] = $this->buildSign($this->buildQuery($params));
        return $params;
    }

    public function buildQuery($query): string
    {
        if (!is_array($query) || empty($query)) {
            throw new \Exception('参数构造错误');
        }
        ksort($query);

        $params = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '' || !is_scalar($value)) {
                continue;
            }
            $params[] = $key . '=' . (is_float($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : (string) $value);
        }
        return implode('&', $params);
    }

    private function formatPublicKey(string $key): string
    {
        $trimmed = trim(str_replace("\r\n", "\n", $key));
        if (str_contains($trimmed, 'BEGIN PUBLIC KEY')) {
            return $trimmed;
        }
        $stripped = preg_replace('/\s+/', '', $trimmed) ?? '';
        return "-----BEGIN PUBLIC KEY-----\n" . wordwrap($stripped, 64, "\n", true) . "\n-----END PUBLIC KEY-----";
    }

    private function formatPrivateKey(string $key): string
    {
        $trimmed = trim(str_replace("\r\n", "\n", $key));
        if (str_contains($trimmed, 'BEGIN RSA PRIVATE KEY') || str_contains($trimmed, 'BEGIN PRIVATE KEY')) {
            return $trimmed;
        }
        $stripped = preg_replace('/\s+/', '', $trimmed) ?? '';
        return "-----BEGIN RSA PRIVATE KEY-----\n" . wordwrap($stripped, 64, "\n", true) . "\n-----END RSA PRIVATE KEY-----";
    }

    private function buildSign(string $signData): string
    {
        $pem = $this->formatPrivateKey((string) $this->privateKey);
        $privateId = openssl_pkey_get_private($pem, '');
        if ($privateId === false) {
            throw new \Exception('支付宝应用私钥格式无效');
        }

        $signature = '';
        $algo = $this->signType === 'RSA2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
        if (!openssl_sign($signData, $signature, $privateId, $algo)) {
            throw new \Exception('支付宝请求签名失败');
        }

        return base64_encode($signature);
    }
}
