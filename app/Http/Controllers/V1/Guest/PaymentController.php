<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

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
            if (!is_int($verify['total_amount']) || $verify['total_amount'] < 0) return $this->fail([422, 'Invalid amount']);
            HookManager::call('payment.notify.verified', $verify);
            $payment = \App\Models\Payment::where('uuid', $uuid)->firstOrFail();
            $handled = \Illuminate\Support\Facades\DB::transaction(function () use ($verify, $payment, $method) {
                $order = Order::where('trade_no', $verify['trade_no'])->lockForUpdate()->first();
                if (!$order || (int) $order->payment_id !== (int) $payment->id || $payment->payment !== $method) return false;
                if (isset($verify['total_amount']) && (int) $verify['total_amount'] !== (int) $order->total_amount + (int) $order->handling_amount) return false;
                return $this->handle($verify['trade_no'], $verify['callback_no']);
            });
            if (!$handled) return $this->fail([422, 'Payment mismatch or fulfillment failed']);
            return (isset($verify['custom_result']) ? $verify['custom_result'] : 'success');
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function handle($tradeNo, $callbackNo)
    {
        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            return false;
        }
        if ((int) $order->status === Order::STATUS_COMPLETED) return true;
        if (!in_array((int) $order->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true)) return false;
        $orderService = new OrderService($order);
        if (!$orderService->paid($callbackNo)) {
            return false;
        }

        HookManager::call('payment.notify.success', $order);
        return true;
    }
}
