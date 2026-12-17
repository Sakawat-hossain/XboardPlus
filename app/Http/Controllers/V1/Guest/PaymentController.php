<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentLedger;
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
            $adminNotice = null;
            $callbackNo = (string) $verify['callback_no'];
            $verifiedAmount = (int) $verify['total_amount'];

            $handled = DB::transaction(function () use ($verify, $payment, $method, $callbackNo, $verifiedAmount, &$adminNotice) {
                $order = Order::where('trade_no', $verify['trade_no'])->lockForUpdate()->first();
                if (!$order) {
                    return false;
                }

                $expectedAmount = PaymentGuard::resolveExpectedAmount($order, $payment, (string) $method);
                if ($expectedAmount === null) {
                    PaymentGuard::alertMismatch($order, $payment, 'uninitiated_or_mismatched_channel', [
                        'callback_amount' => $verifiedAmount,
                    ]);
                    return false;
                }

                if ($verifiedAmount !== $expectedAmount) {
                    PaymentGuard::alertMismatch($order, $payment, 'amount_mismatch', [
                        'expected_amount' => $expectedAmount,
                        'callback_amount' => $verifiedAmount,
                    ]);
                    return false;
                }

                $now = now()->timestamp;
                $fee = max(0, $expectedAmount - (int) $order->total_amount);
                $status = (int) $order->status;

                // Terminal cancelled state: either first-time late balance credit OR duplicate/conflicting second real payment.
                if ($status === Order::STATUS_CANCELLED) {
                    if (!empty($order->callback_no)) {
                        return $this->recordTerminalCallback(
                            $order,
                            $payment,
                            $callbackNo,
                            $verifiedAmount,
                            $expectedAmount,
                            $fee,
                            $now,
                            $adminNotice
                        );
                    }

                    $user = User::whereKey($order->user_id)->lockForUpdate()->first();
                    if (!$user) {
                        return false;
                    }
                    if (!(new UserService())->addBalance($user->id, $verifiedAmount)) {
                        throw new \RuntimeException('Failed to credit late callback balance');
                    }

                    $order->payment_id = $payment->id;
                    $order->handling_amount = $fee;
                    $order->callback_no = $callbackNo;
                    $order->paid_at = $now;
                    $order->saveOrFail();

                    PaymentLedger::create([
                        'order_id' => $order->id,
                        'trade_no' => $order->trade_no,
                        'user_id' => $user->id,
                        'payment_id' => $payment->id,
                        'callback_no' => $callbackNo,
                        'verified_amount' => $verifiedAmount,
                        'expected_amount' => $expectedAmount,
                        'handling_amount' => $fee,
                        'balance_delta' => $verifiedAmount,
                        'outcome' => PaymentLedger::OUTCOME_LATE_BALANCE_CREDIT,
                        'reconciliation_status' => PaymentLedger::RECON_NONE,
                        'notes' => 'Late callback on cancelled order credited once to wallet balance',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $adminNotice = sprintf(
                        "💳 已取消订单收到延迟付款，已自动退回账户余额\n订单：`%s`\n用户ID：`%d`\n入账金额：`%.2f`",
                        $order->trade_no,
                        $user->id,
                        $verifiedAmount / 100
                    );
                    return true;
                }

                // Completed, discounted, or processing with an already recorded callback_no: do not mutate order fields or fulfill again.
                if (
                    in_array($status, [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED], true)
                    || ($status === Order::STATUS_PROCESSING && !empty($order->callback_no))
                ) {
                    return $this->recordTerminalCallback(
                        $order,
                        $payment,
                        $callbackNo,
                        $verifiedAmount,
                        $expectedAmount,
                        $fee,
                        $now,
                        $adminNotice
                    );
                }

                if ((int) $order->payment_id !== (int) $payment->id || (int) $order->handling_amount !== $fee) {
                    $order->payment_id = $payment->id;
                    $order->handling_amount = $fee;
                    $order->saveOrFail();
                }

                if (!$this->handle($order, $callbackNo)) {
                    return false;
                }

                PaymentLedger::create([
                    'order_id' => $order->id,
                    'trade_no' => $order->trade_no,
                    'user_id' => $order->user_id,
                    'payment_id' => $payment->id,
                    'callback_no' => $callbackNo,
                    'verified_amount' => $verifiedAmount,
                    'expected_amount' => $expectedAmount,
                    'handling_amount' => $fee,
                    'balance_delta' => 0,
                    'outcome' => PaymentLedger::OUTCOME_FULFILLED,
                    'reconciliation_status' => PaymentLedger::RECON_NONE,
                    'notes' => 'Order fulfilled from verified payment callback',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            });

            if (!$handled) {
                return $this->fail([422, 'Payment mismatch or fulfillment failed']);
            }

            if ($adminNotice !== null) {
                try {
                    app(TelegramService::class)->sendDirectAdminAlert($adminNotice, 4);
                } catch (\Throwable) {
                }
            }

            return $verify['custom_result'] ?? 'success';
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function recordTerminalCallback(
        Order $order,
        Payment $payment,
        string $callbackNo,
        int $verifiedAmount,
        int $expectedAmount,
        int $fee,
        int $now,
        ?string &$adminNotice
    ): bool {
        $sameCallback = ((string) $order->callback_no === $callbackNo && (int) $order->payment_id === (int) $payment->id);
        if ($sameCallback) {
            $exists = PaymentLedger::where('order_id', $order->id)
                ->where('payment_id', $payment->id)
                ->where('callback_no', $callbackNo)
                ->where('outcome', PaymentLedger::OUTCOME_DUPLICATE_IGNORED)
                ->exists();
            if (!$exists) {
                PaymentLedger::create([
                    'order_id' => $order->id,
                    'trade_no' => $order->trade_no,
                    'user_id' => $order->user_id,
                    'payment_id' => $payment->id,
                    'callback_no' => $callbackNo,
                    'verified_amount' => $verifiedAmount,
                    'expected_amount' => $expectedAmount,
                    'handling_amount' => $fee,
                    'balance_delta' => 0,
                    'outcome' => PaymentLedger::OUTCOME_DUPLICATE_IGNORED,
                    'reconciliation_status' => PaymentLedger::RECON_NONE,
                    'notes' => 'Idempotent duplicate callback ignored',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            return true;
        }

        // Distinct second real payment against an already-settled/cancelled/discounted order -> flag for reconciliation.
        $alreadyFlagged = PaymentLedger::where('order_id', $order->id)
            ->where('payment_id', $payment->id)
            ->where('callback_no', $callbackNo)
            ->where('outcome', PaymentLedger::OUTCOME_RECONCILIATION_REQUIRED)
            ->exists();
        if (!$alreadyFlagged) {
            PaymentLedger::create([
                'order_id' => $order->id,
                'trade_no' => $order->trade_no,
                'user_id' => $order->user_id,
                'payment_id' => $payment->id,
                'callback_no' => $callbackNo,
                'verified_amount' => $verifiedAmount,
                'expected_amount' => $expectedAmount,
                'handling_amount' => $fee,
                'balance_delta' => 0,
                'outcome' => PaymentLedger::OUTCOME_RECONCILIATION_REQUIRED,
                'reconciliation_status' => PaymentLedger::RECON_PENDING,
                'notes' => sprintf(
                    'Second real payment detected (order status=%d, original payment_id=%d, original callback=%s)',
                    (int) $order->status,
                    (int) $order->payment_id,
                    (string) $order->callback_no
                ),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $adminNotice = sprintf(
                "⚠️ 订单收到重复实付通知，需人工对账\n订单：`%s`\n通道：`%s` (#%d)\n新流水号：`%s`\n金额：`%.2f`",
                $order->trade_no,
                $payment->payment,
                $payment->id,
                $callbackNo,
                $verifiedAmount / 100
            );
        }

        return true;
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
