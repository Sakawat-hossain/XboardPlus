<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\{Order, OrderCheckoutAttempt, Payment};
use Illuminate\Support\Facades\DB;

class OrderCheckoutService
{
    public function checkout(int $userId, string $tradeNo, int $paymentId, ?string $clientToken = null): array
    {
        $claim = DB::transaction(function () use ($userId, $tradeNo, $paymentId) {
            $order = Order::where('trade_no', $tradeNo)->where('user_id', $userId)->lockForUpdate()->first();
            if (!$order || (int) $order->status !== Order::STATUS_PENDING) {
                throw new ApiException('Order does not exist or has been paid');
            }
            if ((int) $order->total_amount <= 0) {
                return ['free' => $order];
            }
            if ($paymentId <= 0) {
                throw new ApiException('Invalid payment method');
            }

            $existing = OrderCheckoutAttempt::where('order_id', $order->id)
                ->where('payment_id', $paymentId)
                ->first();
            if ($existing) {
                if ($existing->state === 'ready') {
                    return ['result' => $existing->result];
                }
                throw new ApiException('Checkout is in progress or awaiting reconciliation; retrying the gateway is disabled', 409);
            }

            $payment = Payment::whereKey($paymentId)->where('enable', true)->first();
            if (!$payment) {
                throw new ApiException('Payment method is not available');
            }

            $fee = (int) round(
                (int) $order->total_amount * ((float) ($payment->handling_fee_percent ?? 0) / 100)
                + (float) ($payment->handling_fee_fixed ?? 0)
            );
            if ($fee < 0) {
                throw new ApiException('Invalid payment handling fee');
            }

            $expectedCents = (int) $order->total_amount + $fee;
            $order->payment_id = $paymentId;
            $order->handling_amount = $fee;
            $order->saveOrFail();

            $attempt = OrderCheckoutAttempt::create([
                'order_id' => $order->id,
                'payment_id' => $paymentId,
                'expected_amount' => $expectedCents,
                'state' => 'pending',
            ]);

            PaymentGuard::recordInitiated($order->trade_no, $paymentId, $expectedCents);

            return compact('order', 'payment', 'attempt', 'expectedCents');
        });

        if (isset($claim['free'])) {
            if (!(new OrderService($claim['free']))->paid($claim['free']->trade_no)) {
                throw new ApiException('Payment fulfillment failed');
            }
            return ['type' => -1, 'data' => true];
        }

        if (isset($claim['result'])) {
            return $claim['result'];
        }

        try {
            // Commit the reservation before the network call so concurrent identical retries are suppressed.
            $gateway = app()->makeWith(PaymentService::class, ['method' => $claim['payment']->payment, 'id' => $claim['payment']->id]);
            $result = $gateway->pay([
                'trade_no' => $claim['order']->trade_no,
                'total_amount' => $claim['expectedCents'],
                'user_id' => $userId,
                'stripe_token' => $clientToken,
            ]);
            if (!isset($result['type'], $result['data'])) {
                throw new \RuntimeException('Invalid gateway response');
            }
            $claim['attempt']->update(['state' => 'ready', 'result' => $result]);
            return $result;
        } catch (\Throwable $e) {
            // Keep the attempt marked unknown; a delayed webhook on this channel remains verifiable.
            $claim['attempt']->update(['state' => 'unknown']);
            throw new ApiException('Gateway result is uncertain; this channel needs reconciliation before retrying', 409);
        }
    }
}
