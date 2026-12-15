<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentGuard;
use App\Services\PaymentService;
use App\Services\Plugin\HookManager;
use App\Services\TelegramService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        try {
            $paymentService = new PaymentService($method, null, $uuid);
            $verify = $paymentService->notify($request->input());
            if (is_array($verify) && ($verify['ignored'] ?? false) === true) {
                return $verify['custom_result'] ?? 'success';
            }
            if (!is_array($verify) || !isset($verify['trade_no'], $verify['callback_no'], $verify['total_amount'])) {
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            if (!is_int($verify['total_amount']) || $verify['total_amount'] < 0) {
                return $this->fail([422, 'Invalid amount']);
            }
            HookManager::call('payment.notify.verified', $verify);

            $payment = Payment::where('uuid', $uuid)->firstOrFail();
            $lateCancelledNotice = null;

            $handled = DB::transaction(function () use ($verify, $payment, $method, &$lateCancelledNotice) {
                $order = Order::where('trade_no', $verify['trade_no'])->lockForUpdate()->first();
                if (!$order) {
                    return false;
                }

                $expectedAmount = PaymentGuard::resolveExpectedAmount($order, $payment, (string) $method);
                if ($expectedAmount === null) {
                    PaymentGuard::alertMismatch($order, $payment, 'uninitiated_or_mismatched_channel', [
                        'callback_amount' => $verify['total_amount'],
                    ]);
                    return false;
                }

                if ((int) $verify['total_amount'] !== $expectedAmount) {
                    PaymentGuard::alertMismatch($order, $payment, 'amount_mismatch', [
                        'expected_amount' => $expectedAmount,
                        'callback_amount' => $verify['total_amount'],
                    ]);
                    return false;
                }

                // Late callback on an already-cancelled order: credit wallet balance once idempotently.
                if ((int) $order->status === Order::STATUS_CANCELLED) {
                    if (!empty($order->callback_no)) {
                        return true;
                    }
                    $user = User::whereKey($order->user_id)->lockForUpdate()->first();
                    if (!$user) {
                        return false;
                    }
                    if (!(new UserService())->addBalance($user->id, (int) $verify['total_amount'])) {
                        throw new \RuntimeException('Failed to credit late callback balance');
                    }
                    $order->payment_id = $payment->id;
                    $order->callback_no = (string) $verify['callback_no'];
                    $order->paid_at = time();
                    $order->saveOrFail();

                    $lateCancelledNotice = sprintf(
                        "💳 已取消订单收到延迟付款，已自动退回账户余额\n订单：`%s`\n用户ID：`%d`\n入账金额：`%.2f`",
                        $order->trade_no,
                        $user->id,
                        ((int) $verify['total_amount']) / 100
                    );
                    return true;
                }

                if ((int) $order->payment_id !== (int) $payment->id) {
                    $fee = max(0, $expectedAmount - (int) $order->total_amount);
                    $order->payment_id = $payment->id;
                    $order->handling_amount = $fee;
                    $order->saveOrFail();
                }

                return $this->handle($order, $verify['callback_no']);
            });

            if (!$handled) {
                return $this->fail([422, 'Payment mismatch or fulfillment failed']);
            }

            if ($lateCancelledNotice !== null) {
                try {
                    app(TelegramService::class)->sendDirectAdminAlert($lateCancelledNotice, 4);
                } catch (\Throwable) {
                }
            }

            return $verify['custom_result'] ?? 'success';
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function handle(Order $order, string $callbackNo): bool
    {
        if ((int) $order->status === Order::STATUS_COMPLETED) {
            return true;
        }
        if (!in_array((int) $order->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true)) {
            return false;
        }
        $orderService = new OrderService($order);
        if (!$orderService->paid($callbackNo)) {
            return false;
        }

        HookManager::call('payment.notify.success', $order);
        return true;
    }
}
