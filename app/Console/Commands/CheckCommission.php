<?php

namespace App\Console\Commands;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckCommission extends Command
{
    protected $signature = 'check:commission';
    protected $description = '返佣服务';

    public function handle(): void
    {
        $this->autoCheck();
        $this->autoPayCommission();
    }

    public function autoCheck(): void
    {
        if ((int) admin_setting('commission_auto_check_enable', 1)) {
            Order::where('commission_status', 0)
                ->whereNotNull('invite_user_id')
                ->where('status', Order::STATUS_COMPLETED)
                ->where('updated_at', '<=', strtotime('-3 day', time()))
                ->update([
                    'commission_status' => 1,
                ]);
        }
    }

    public function autoPayCommission(): void
    {
        $orderIds = Order::where('commission_status', 1)
            ->where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('invite_user_id')
            ->orderBy('id')
            ->pluck('id');

        foreach ($orderIds as $orderId) {
            try {
                DB::transaction(function () use ($orderId) {
                    $order = Order::whereKey($orderId)->lockForUpdate()->first();
                    if (
                        !$order
                        || (int) $order->status !== Order::STATUS_COMPLETED
                        || (int) $order->commission_status !== 1
                        || !$order->invite_user_id
                    ) {
                        return;
                    }

                    if ((int) $order->commission_balance > 0) {
                        $this->payHandle((int) $order->invite_user_id, $order);
                    }

                    $order->commission_status = 2;
                    $order->saveOrFail();
                }, 3);
            } catch (\Throwable $e) {
                Log::error('Commission payout failed for order', [
                    'order_id' => $orderId,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
        }
    }

    public function payHandle(int $inviteUserId, Order $order): bool
    {
        $level = 3;
        if ((int) admin_setting('commission_distribution_enable', 0)) {
            $commissionShareLevels = [
                0 => (int) admin_setting('commission_distribution_l1'),
                1 => (int) admin_setting('commission_distribution_l2'),
                2 => (int) admin_setting('commission_distribution_l3'),
            ];
        } else {
            $commissionShareLevels = [
                0 => 100,
            ];
        }

        $visited = [(int) $order->user_id => true];
        for ($l = 0; $l < $level; $l++) {
            if ($inviteUserId <= 0 || isset($visited[$inviteUserId])) {
                break;
            }
            $visited[$inviteUserId] = true;

            $inviter = User::whereKey($inviteUserId)->lockForUpdate()->first();
            if (!$inviter) {
                break;
            }

            if (!isset($commissionShareLevels[$l])) {
                $inviteUserId = (int) ($inviter->invite_user_id ?? 0);
                continue;
            }

            $commissionBalance = (int) round(((float) $order->commission_balance) * ((float) $commissionShareLevels[$l] / 100));
            if ($commissionBalance <= 0) {
                $inviteUserId = (int) ($inviter->invite_user_id ?? 0);
                continue;
            }

            if ((int) admin_setting('withdraw_close_enable', 0)) {
                $inviter->increment('balance', $commissionBalance);
            } else {
                $inviter->increment('commission_balance', $commissionBalance);
            }

            CommissionLog::create([
                'invite_user_id' => $inviteUserId,
                'user_id' => $order->user_id,
                'trade_no' => $order->trade_no,
                'order_amount' => $order->total_amount,
                'get_amount' => $commissionBalance,
            ]);

            $order->actual_commission_balance = ((int) $order->actual_commission_balance) + $commissionBalance;
            $inviteUserId = (int) ($inviter->invite_user_id ?? 0);
        }

        return true;
    }
}
