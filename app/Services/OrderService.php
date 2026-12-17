<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

class OrderService
{
    const STR_TO_TIME = [
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36
    ];
    public $order;
    public $user;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }
            (new PlanService($plan))->validatePurchase($user, $period);
            $newPeriod = PlanService::getPeriodKey($period);

            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => (int) round(optional($plan->prices)[$newPeriod] * 100),
            ]);

            $orderService = new self($order);

            if ($couponCode) {
                $orderService->applyCoupon($couponCode);
            }

            $orderService->setVipDiscount($user);
            $orderService->setOrderType($user);
            $orderService->setInvite(user: $user);

            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, $userService);
            }

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public function open(): void
    {
        $opened = DB::transaction(function () {
            $order = Order::lockForUpdate()->findOrFail($this->order->id);
            if ((int) $order->status !== Order::STATUS_PROCESSING) {
                return false;
            }
            $this->order = $order;
            $plan = Plan::findOrFail($order->plan_id);
            $this->user = User::lockForUpdate()->findOrFail($order->user_id);
            HookManager::call('order.open.before', $order);
            if ($order->refund_amount) {
                $this->user->balance += $order->refund_amount;
            }
            if (!empty($order->surplus_order_ids)) {
                $uniqueIds = array_values(array_unique(array_map('intval', $order->surplus_order_ids)));
                $creditOrders = Order::whereIn('id', $uniqueIds)->lockForUpdate()->get();
                if (
                    $creditOrders->count() !== count($uniqueIds)
                    || $creditOrders->contains(fn ($creditOrder) => (int) $creditOrder->status !== Order::STATUS_COMPLETED)
                ) {
                    throw new ApiException(__('Upgrade credit has already been consumed by another order'));
                }
                Order::whereIn('id', $uniqueIds)->update(['status' => Order::STATUS_DISCOUNTED]);
            }
            $normalizedPeriod = PlanService::getPeriodKey((string) $order->period);
            $wasExhausted = $this->user->transfer_enable > 0
                && (($this->user->u ?? 0) + ($this->user->d ?? 0)) >= $this->user->transfer_enable;

            $didReset = match ($normalizedPeriod) {
                Plan::PERIOD_ONETIME => $this->buyByOneTime($order, $plan),
                Plan::PERIOD_RESET_TRAFFIC => $this->resetTrafficOrFailAndReturnTrue(),
                default => $this->buyByPeriod($order, $plan, $wasExhausted),
            };
            if ($normalizedPeriod !== Plan::PERIOD_RESET_TRAFFIC) {
                $this->setSpeedLimit($plan->speed_limit);
                $this->setDeviceLimit($plan->device_limit);
            }
            $this->user->saveOrFail();
            $eventId = match ((int) $order->type) {
                Order::TYPE_NEW_PURCHASE => admin_setting('new_order_event_id', 0),
                Order::TYPE_RENEWAL => admin_setting('renew_order_event_id', 0),
                Order::TYPE_UPGRADE => admin_setting('change_order_event_id', 0),
                default => 0,
            };
            if ($eventId && !$didReset) {
                $this->openEvent($eventId);
            }
            $order->status = Order::STATUS_COMPLETED;
            $order->saveOrFail();
            return true;
        });
        if ($opened) {
            HookManager::call('order.open.after', $this->order);
        }
    }

    private function resetTrafficOrFailAndReturnTrue(): bool
    {
        $this->resetTrafficOrFail();
        return true;
    }

    private function resetTrafficOrFail(): void
    {
        if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
            throw new \RuntimeException('Traffic reset failed; order remains retryable.');
        }
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        $now = now()->timestamp;
        $normalizedPeriod = PlanService::getPeriodKey((string) $order->period);
        if ($normalizedPeriod === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
        } else if ($user->plan_id !== NULL && $order->plan_id !== $user->plan_id && ($user->expired_at > $now || $user->expired_at === NULL)) {
            if (!(int) admin_setting('plan_change_enable', 1))
                throw new ApiException('目前不允许更改订阅，请联系客服或提交工单操作');
            $order->type = Order::TYPE_UPGRADE;
            if ((int) admin_setting('surplus_enable', 1))
                $this->getSurplusValue($user, $order);
            if ($order->surplus_amount >= $order->total_amount) {
                $order->refund_amount = (int) ($order->surplus_amount - $order->total_amount);
                $order->total_amount = 0;
            } else {
                $order->total_amount = (int) ($order->total_amount - $order->surplus_amount);
            }
        } else if (($user->expired_at === null || $user->expired_at > $now) && $order->plan_id == $user->plan_id) { // 用户订阅未过期或按流量订阅 且购买订阅与当前订阅相同 === 续费
            $order->type = Order::TYPE_RENEWAL;
        } else { // 新购
            $order->type = Order::TYPE_NEW_PURCHASE;
        }
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        $price = max(0, (int) $order->total_amount);
        $vip = (int) round($price * max(0, min(100, (float) $user->discount)) / 100);
        $order->discount_amount = min($price, max(0, (int) $order->discount_amount) + $vip);
        $order->total_amount = $price - $order->discount_amount;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        if ($user->invite_user_id && ($order->total_amount <= 0))
            return;
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        $commissionType = (int) $inviter->commission_type;
        if ($commissionType === User::COMMISSION_TYPE_SYSTEM) {
            $commissionType = (bool) admin_setting('commission_first_time_enable', true) ? User::COMMISSION_TYPE_ONETIME : User::COMMISSION_TYPE_PERIOD;
        }
        $isCommission = false;
        switch ($commissionType) {
            case User::COMMISSION_TYPE_PERIOD:
                $isCommission = true;
                break;
            case User::COMMISSION_TYPE_ONETIME:
                $isCommission = !$this->haveValidOrder($user);
                break;
        }

        if (!$isCommission)
            return;
        if ($inviter->commission_rate) {
            $order->commission_balance = $order->total_amount * ($inviter->commission_rate / 100);
        } else {
            $order->commission_balance = $order->total_amount * (admin_setting('invite_commission', 10) / 100);
        }
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->first();
    }

    private function getSurplusValue(User $user, Order $order)
    {
        $reservedIds = Order::where('user_id', $user->id)
            ->where('type', Order::TYPE_UPGRADE)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->whereNotNull('surplus_order_ids')
            ->pluck('surplus_order_ids')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($user->expired_at === NULL) {
            $lastOneTimeOrder = Order::where('user_id', $user->id)
                ->where('period', Plan::PERIOD_ONETIME)
                ->where('status', Order::STATUS_COMPLETED)
                ->when(!empty($reservedIds), fn ($q) => $q->whereNotIn('id', $reservedIds))
                ->orderBy('id', 'DESC')
                ->first();
            if (!$lastOneTimeOrder) {
                $order->surplus_amount = 0;
                $order->surplus_order_ids = [];
                return;
            }
            $nowUserTraffic = Helper::transferToGB($user->transfer_enable);
            if (!$nowUserTraffic) {
                return;
            }
            $paidTotalAmount = max(0, (int) ($lastOneTimeOrder->term_net_amount ?? (
                (int) $lastOneTimeOrder->total_amount
                + (int) $lastOneTimeOrder->balance_amount
                + (int) $lastOneTimeOrder->surplus_amount
                - (int) $lastOneTimeOrder->refund_amount
            )));
            if (!$paidTotalAmount) {
                return;
            }
            $trafficUnitPrice = $paidTotalAmount / $nowUserTraffic;
            $notUsedTraffic = max(0, $nowUserTraffic - Helper::transferToGB(($user->u ?? 0) + ($user->d ?? 0)));
            $order->surplus_amount = (int) round(max(0, $trafficUnitPrice * $notUsedTraffic));
            $order->surplus_order_ids = Order::where('user_id', $user->id)
                ->where('period', '!=', Plan::PERIOD_RESET_TRAFFIC)
                ->where('status', Order::STATUS_COMPLETED)
                ->when(!empty($reservedIds), fn ($q) => $q->whereNotIn('id', $reservedIds))
                ->pluck('id')
                ->all();
            return;
        }

        $orders = Order::query()
            ->where('user_id', $user->id)
            ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_ONETIME])
            ->where('status', Order::STATUS_COMPLETED)
            ->when(!empty($reservedIds), fn ($q) => $q->whereNotIn('id', $reservedIds))
            ->orderBy('id', 'ASC')
            ->get();

        if ($orders->isEmpty()) {
            $order->surplus_amount = 0;
            $order->surplus_order_ids = [];
            return;
        }

        $nowTs = now()->timestamp;
        $tz = (string) config('app.timezone', 'UTC');
        $applyTrafficCap = (int) admin_setting('change_order_event_id', 0) === 1;
        $trafficRatio = null;
        if ($applyTrafficCap && (int) $user->transfer_enable > 0) {
            $remainBytes = max(0, (int) $user->transfer_enable - ((int) ($user->u ?? 0) + (int) ($user->d ?? 0)));
            $trafficRatio = min(1.0, $remainBytes / (int) $user->transfer_enable);
        }

        $hasAllRecordedTerms = $orders->every(fn ($item) => $item->term_start_at !== null && $item->term_end_at !== null);
        $terms = [];
        $ambiguousReasons = [];

        if ($hasAllRecordedTerms) {
            $maxTermEnd = null;
            foreach ($orders as $item) {
                $start = (int) $item->term_start_at;
                $end = (int) $item->term_end_at;
                $net = max(0, (int) ($item->term_net_amount ?? (
                    (int) $item->total_amount + (int) $item->balance_amount + (int) $item->surplus_amount - (int) $item->refund_amount
                )));
                $maxTermEnd = $maxTermEnd === null ? $end : max($maxTermEnd, $end);
                $terms[] = ['order' => $item, 'start' => $start, 'end' => $end, 'net' => $net];
            }
            if ($maxTermEnd !== null && abs($maxTermEnd - (int) $user->expired_at) > 60) {
                $ambiguousReasons[] = 'subscription_expiry_differs_from_recorded_terms';
            }
        } else {
            // Reconstruct current active streak conservatively when older orders predate term columns.
            $ambiguousReasons[] = 'legacy_orders_missing_term_bounds';
            $cursorEnd = null;
            $streakTerms = [];
            foreach ($orders as $item) {
                $periodKey = PlanService::getPeriodKey((string) $item->period);
                $months = self::STR_TO_TIME[$periodKey] ?? 0;
                $anchor = (int) ($item->paid_at ?: $item->created_at);
                if ($cursorEnd !== null && $anchor > $cursorEnd) {
                    $streakTerms = [];
                    $cursorEnd = null;
                }
                $start = ($item->term_start_at !== null)
                    ? (int) $item->term_start_at
                    : ($cursorEnd !== null ? max($anchor, $cursorEnd) : $anchor);
                $end = ($item->term_end_at !== null)
                    ? (int) $item->term_end_at
                    : Carbon::createFromTimestamp($start, $tz)->addMonthsNoOverflow($months)->timestamp;
                $net = max(0, (int) ($item->term_net_amount ?? (
                    (int) $item->total_amount + (int) $item->balance_amount + (int) $item->surplus_amount - (int) $item->refund_amount
                )));
                $cursorEnd = $end;
                $streakTerms[] = ['order' => $item, 'start' => $start, 'end' => $end, 'net' => $net];
            }
            $terms = $streakTerms;
            if ($cursorEnd !== null && abs($cursorEnd - (int) $user->expired_at) > 60) {
                $ambiguousReasons[] = 'legacy_timeline_mismatch';
            }
        }

        $totalCredit = 0.0;
        $eligibleOrderIds = [];
        foreach ($terms as $term) {
            /** @var Order $termOrder */
            $termOrder = $term['order'];
            $start = $term['start'];
            $end = $term['end'];
            $net = $term['net'];

            if ($end <= $start || $end <= $nowTs || $net <= 0) {
                continue;
            }
            if ((int) $termOrder->plan_id !== (int) $user->plan_id && $termOrder->term_start_at === null) {
                $ambiguousReasons[] = 'plan_mismatch_in_legacy_history';
                continue;
            }

            if ($start >= $nowTs) {
                // Future prepaid term: preserve 100% of net value.
                $ratio = 1.0;
            } else {
                // Active term: prorate strictly by remaining seconds; apply optional traffic cap only to active term.
                $ratio = ($end - $nowTs) / ($end - $start);
                if ($trafficRatio !== null) {
                    $ratio = min($ratio, $trafficRatio);
                }
            }

            $credit = $net * max(0.0, min(1.0, $ratio));
            if ($credit > 0) {
                $totalCredit += $credit;
                $eligibleOrderIds[] = $termOrder->id;
            }
        }

        if (!empty($ambiguousReasons)) {
            $order->surplus_review_required = true;
            $order->surplus_review_reason = implode(',', array_unique($ambiguousReasons));
        }

        $order->surplus_amount = (int) max(0, round($totalCredit));
        $order->surplus_order_ids = $eligibleOrderIds;
    }

    public function paid(string $callbackNo)
    {
        try {
            $processable = DB::transaction(function () use ($callbackNo) {
                $order = Order::lockForUpdate()->findOrFail($this->order->id);
                if ((int) $order->status === Order::STATUS_PENDING) {
                    $order->status = Order::STATUS_PROCESSING;
                    $order->paid_at = time();
                    $order->callback_no = $callbackNo;
                    $order->saveOrFail();
                }
                $this->order = $order;
                return in_array((int) $order->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED], true);
            });
            if (!$processable) return false;
            if ((int) $this->order->status === Order::STATUS_PROCESSING) {
                OrderHandleJob::dispatchSync($this->order->trade_no);
            }
            return true;
        } catch (\Throwable $e) {
            Log::error($e);
            return false;
        }
    }

    public function cancel(): bool
    {
        try {
            $changed = DB::transaction(function () {
                $order = Order::lockForUpdate()->findOrFail($this->order->id);
                $this->order = $order;
                if ((int) $order->status === Order::STATUS_CANCELLED) return false;
                if ((int) $order->status !== Order::STATUS_PENDING) {
                    throw new \RuntimeException('Only pending orders can be cancelled.');
                }
                HookManager::call('order.cancel.before', $order);
                if ($order->balance_amount && !(new UserService())->addBalance($order->user_id, $order->balance_amount)) {
                    throw new \RuntimeException('Failed to refund balance.');
                }
                if ($order->coupon_id) {
                    \App\Models\Coupon::whereKey($order->coupon_id)
                        ->whereNotNull('limit_use')
                        ->increment('limit_use');
                }
                $order->status = Order::STATUS_CANCELLED;
                $order->saveOrFail();
                return true;
            });
            if ($changed) HookManager::call('order.cancel.after', $this->order);
            return true;
        } catch (\Throwable $e) {
            Log::error($e);
            return false;
        }
    }

    private function setSpeedLimit($speedLimit)
    {
        $this->user->speed_limit = $speedLimit;
    }

    private function setDeviceLimit($deviceLimit)
    {
        $this->user->device_limit = $deviceLimit;
    }

    private function buyByPeriod(Order $order, Plan $plan, bool $wasExhausted = false): bool
    {
        $now = now()->timestamp;
        if ((int) $order->type === Order::TYPE_UPGRADE) {
            $this->user->expired_at = $now;
        }
        $wasPermanent = $this->user->expired_at === NULL;
        $shouldReset = $wasPermanent || (int) $order->type === Order::TYPE_NEW_PURCHASE || $wasExhausted;

        $termStart = ($this->user->expired_at === null || (int) $this->user->expired_at < $now)
            ? $now
            : (int) $this->user->expired_at;
        $termEnd = $this->getTime($order->period, $termStart);

        app(UserService::class)->applyPlanAttributes($this->user, $plan);
        $this->user->expired_at = $termEnd;

        if (array_key_exists('term_start_at', $order->getAttributes())) {
            $order->term_start_at = $termStart;
            $order->term_end_at = $termEnd;
            $order->term_net_amount = max(0, (int) $order->total_amount + (int) $order->balance_amount + (int) $order->surplus_amount - (int) $order->refund_amount);
        }

        if ($shouldReset) {
            $this->user->saveOrFail();
            $this->user->setRelation('plan', $plan);
            $this->resetTrafficOrFail();
            return true;
        }
        return false;
    }

    private function buyByOneTime(Order $order, Plan $plan): bool
    {
        app(UserService::class)->applyPlanAttributes($this->user, $plan);
        $this->user->expired_at = NULL;
        if (array_key_exists('term_start_at', $order->getAttributes())) {
            $order->term_start_at = now()->timestamp;
            $order->term_end_at = null;
            $order->term_net_amount = max(0, (int) $order->total_amount + (int) $order->balance_amount + (int) $order->surplus_amount - (int) $order->refund_amount);
        }
        $this->user->saveOrFail();
        $this->user->setRelation('plan', $plan);
        $this->resetTrafficOrFail();
        return true;
    }

    /**
     * 计算套餐到期时间
     * @param string $periodKey
     * @param int|null $timestamp
     * @return int
     * @throws ApiException
     */
    public function getTime(string $periodKey, ?int $timestamp = null): int
    {
        $now = now()->timestamp;
        $tz = (string) config('app.timezone', 'UTC');
        $timestamp = ($timestamp === null || $timestamp < $now) ? $now : $timestamp;
        $periodKey = PlanService::getPeriodKey($periodKey);

        if (isset(self::STR_TO_TIME[$periodKey])) {
            $months = self::STR_TO_TIME[$periodKey];
            return Carbon::createFromTimestamp($timestamp, $tz)->addMonthsNoOverflow($months)->timestamp;
        }

        throw new ApiException('无效的套餐周期');
    }

    private function openEvent($eventId)
    {
        switch ((int) $eventId) {
            case 0:
                break;
            case 1:
                $this->resetTrafficOrFail();
                break;
        }
    }

    protected function applyCoupon(string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($this->order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $this->order->coupon_id = $couponService->getId();
    }

    /**
     * Summary of handleUserBalance
     * @param User $user
     * @param UserService $userService
     * @return void
     */
    protected function handleUserBalance(User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $this->order->total_amount;

        if ($remainingBalance >= 0) {
            if (!$userService->addBalance($this->order->user_id, -$this->order->total_amount)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $this->order->total_amount;
            $this->order->total_amount = 0;
        } else {
            if (!$userService->addBalance($this->order->user_id, -$user->balance)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $user->balance;
            $this->order->total_amount = $this->order->total_amount - $user->balance;
        }
    }
}
