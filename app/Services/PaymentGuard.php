<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderCheckoutAttempt;
use App\Models\Payment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tracks initiated payment channels per order and guards webhook amount/channel verification.
 */
class PaymentGuard
{
    private const CACHE_PREFIX = 'payment_guard:';
    private const ALERT_PREFIX = 'payment_mismatch_alert:';
    private const CACHE_TTL_SECONDS = 86400;
    private const ALERT_TTL_SECONDS = 3600;

    public static function recordInitiated(string $tradeNo, int $paymentId, int $expectedCents): void
    {
        $key = self::CACHE_PREFIX . $tradeNo;
        $map = Cache::get($key);
        if (!is_array($map)) {
            $map = [];
        }
        $map[(string) $paymentId] = $expectedCents;
        Cache::put($key, $map, self::CACHE_TTL_SECONDS);
    }

    public static function resolveExpectedAmount(Order $order, Payment $payment, string $method): ?int
    {
        if ($payment->payment !== $method) {
            return null;
        }

        $attempt = OrderCheckoutAttempt::query()
            ->where('order_id', $order->id)
            ->where('payment_id', $payment->id)
            ->first();
        if ($attempt && $attempt->expected_amount !== null) {
            return (int) $attempt->expected_amount;
        }

        $cacheMap = Cache::get(self::CACHE_PREFIX . $order->trade_no);
        if (is_array($cacheMap) && array_key_exists((string) $payment->id, $cacheMap)) {
            return (int) $cacheMap[(string) $payment->id];
        }

        if ((int) $order->payment_id === (int) $payment->id) {
            return (int) $order->total_amount + (int) $order->handling_amount;
        }

        // Cache-expiry fallback: allow another channel sharing the exact merchant config & fee formula.
        $initiatedIds = OrderCheckoutAttempt::query()
            ->where('order_id', $order->id)
            ->pluck('payment_id')
            ->all();
        if ($order->payment_id) {
            $initiatedIds[] = (int) $order->payment_id;
        }
        $initiatedIds = array_values(array_unique(array_filter(array_map('intval', $initiatedIds))));
        if (empty($initiatedIds)) {
            return null;
        }

        $candidates = Payment::query()
            ->whereIn('id', $initiatedIds)
            ->get()
            ->filter(fn (Payment $candidate) => self::sameMerchantChannel($candidate, $payment));

        if ($candidates->isEmpty()) {
            return null;
        }

        $fee = (int) round(
            (int) $order->total_amount * ((float) ($payment->handling_fee_percent ?? 0) / 100)
            + (float) ($payment->handling_fee_fixed ?? 0)
        );
        if ($fee < 0) {
            return null;
        }

        return (int) $order->total_amount + $fee;
    }

    public static function alertMismatch(Order $order, Payment $payment, string $reason, array $context = []): void
    {
        $dedupeKey = self::ALERT_PREFIX . $order->trade_no . ':' . $payment->id;
        if (!Cache::add($dedupeKey, 1, self::ALERT_TTL_SECONDS)) {
            return;
        }

        Log::warning('Payment callback mismatch rejected', array_merge([
            'trade_no' => $order->trade_no,
            'order_id' => $order->id,
            'order_payment_id' => $order->payment_id,
            'callback_payment_id' => $payment->id,
            'callback_method' => $payment->payment,
            'reason' => $reason,
        ], $context));

        try {
            $msg = sprintf(
                "⚠️ 支付回调校验异常\n订单：`%s`\n原因：`%s`\n回调渠道：#%d (%s)",
                $order->trade_no,
                $reason,
                $payment->id,
                $payment->name ?: $payment->payment
            );
            app(TelegramService::class)->sendDirectAdminAlert($msg, 4);
        } catch (\Throwable) {
        }
    }

    private static function sameMerchantChannel(Payment $a, Payment $b): bool
    {
        if ($a->payment !== $b->payment) {
            return false;
        }
        if ((float) ($a->handling_fee_percent ?? 0) !== (float) ($b->handling_fee_percent ?? 0)) {
            return false;
        }
        if ((int) ($a->handling_fee_fixed ?? 0) !== (int) ($b->handling_fee_fixed ?? 0)) {
            return false;
        }

        $cfgA = self::normalizeMerchantConfig($a->config);
        $cfgB = self::normalizeMerchantConfig($b->config);
        if ($cfgA === [] || $cfgB === []) {
            return false;
        }

        return $cfgA === $cfgB;
    }

    private static function normalizeMerchantConfig(mixed $config): array
    {
        if (is_string($config)) {
            $decoded = json_decode($config, true);
            $config = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($config)) {
            return [];
        }

        $keys = [
            'url',
            'pid',
            'key',
            'app_id',
            'mgate_url',
            'mgate_app_id',
            'mgate_app_secret',
            'mgate_source_currency',
            'coinpayments_merchant_id',
            'coinpayments_ipn_secret',
            'btcpay_url',
            'btcpay_storeId',
            'coinbase_url',
            'coinbase_webhook_key',
        ];

        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $config) && $config[$key] !== null && $config[$key] !== '') {
                $val = trim((string) $config[$key]);
                if (in_array($key, ['url', 'mgate_url', 'btcpay_url', 'coinbase_url'], true)) {
                    $val = rtrim($val, '/');
                }
                $out[$key] = $val;
            }
        }
        return $out;
    }
}
