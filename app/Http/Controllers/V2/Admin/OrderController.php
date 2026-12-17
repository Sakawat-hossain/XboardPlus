<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderAssign;
use App\Http\Requests\Admin\OrderUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{

    public function detail(Request $request)
    {
        $order = Order::with(['user', 'plan', 'commission_log', 'invite_user'])->find($request->input('id'));
        if (!$order)
            return $this->fail([400202, '订单不存在']);
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->get();
        }
        $order['period'] = PlanService::getLegacyPeriod((string) $order->period);
        return $this->success($order);
    }

    public function fetch(Request $request)
    {
        $current = $request->input('current', 1);
        $pageSize = $request->input('pageSize', 10);
        $orderModel = Order::with('plan:id,name');

        if ($request->boolean('is_commission')) {
            $orderModel->commissionEligible();
        }

        $this->applyFiltersAndSorts($request, $orderModel);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $paginatedResults */
        $paginatedResults = $orderModel
            ->latest('created_at')
            ->paginate(
                perPage: $pageSize,
                page: $current
            );

        $paginatedResults->getCollection()->transform(function ($order) {
            $orderArray = $order->toArray();
            $orderArray['period'] = PlanService::getLegacyPeriod((string) $order->period);
            return $orderArray;
        });

        return $this->paginate($paginatedResults);
    }

    private function applyFiltersAndSorts(Request $request, Builder $builder): void
    {
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder);
    }

    private function applyFilters(Request $request, Builder $builder): void
    {
        $filters = $request->input('filter');
        if (!is_array($filters) || empty($filters)) {
            return;
        }

        $allowedFields = [
            'id', 'user_id', 'plan_id', 'payment_id', 'trade_no', 'callback_no',
            'status', 'type', 'period', 'total_amount', 'balance_amount',
            'discount_amount', 'surplus_amount', 'refund_amount',
            'commission_status', 'commission_balance', 'invite_user_id',
            'paid_at', 'created_at', 'updated_at',
        ];

        foreach ($filters as $filter) {
            if (!is_array($filter) || empty($filter['id']) || !is_string($filter['id'])) {
                continue;
            }
            $field = $filter['id'];
            if (!in_array($field, $allowedFields, true)) {
                continue;
            }
            $value = $filter['value'] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $builder->where(function ($query) use ($field, $value) {
                $this->buildFilterQuery($query, $field, $value);
            });
        }
    }

    private function buildFilterQuery(Builder $query, string $field, mixed $value): void
    {
        // Handle array values for 'in' operations
        if (is_array($value)) {
            $query->whereIn($field, $value);
            return;
        }

        // Handle operator-based filtering
        if (!is_string($value) || !str_contains($value, ':')) {
            $query->where($field, 'like', "%{$value}%");
            return;
        }

        [$operator, $filterValue] = explode(':', $value, 2);
        $opLower = strtolower($operator);
        if ($opLower === 'null') {
            $query->whereNull($field);
            return;
        }
        if ($opLower === 'notnull') {
            $query->whereNotNull($field);
            return;
        }

        // Convert numeric strings to appropriate type
        if (is_numeric($filterValue)) {
            $filterValue = strpos($filterValue, '.') !== false
                ? (float) $filterValue
                : (int) $filterValue;
        }

        // Apply operator
        $query->where($field, match ($opLower) {
            'eq' => '=',
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            'like' => 'like',
            'notlike' => 'not like',
            default => 'like'
        }, match ($opLower) {
            'like', 'notlike' => "%{$filterValue}%",
            default => $filterValue
        });
    }

    private function applySorting(Request $request, Builder $builder): void
    {
        $sorts = $request->input('sort');
        if (!is_array($sorts) || empty($sorts)) {
            return;
        }

        $allowedFields = ['id', 'user_id', 'plan_id', 'status', 'type', 'total_amount', 'commission_status', 'commission_balance', 'paid_at', 'created_at', 'updated_at'];
        foreach ($sorts as $sort) {
            if (!is_array($sort) || empty($sort['id']) || !is_string($sort['id'])) {
                continue;
            }
            $field = $sort['id'];
            if (!in_array($field, $allowedFields, true)) {
                continue;
            }
            $direction = !empty($sort['desc']) ? 'DESC' : 'ASC';
            $builder->orderBy($field, $direction);
        }
    }

    public function paid(Request $request)
    {
        $order = Order::where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        if (isset($params['commission_status']) && in_array((int) $params['commission_status'], [1, 2], true) && (int) $order->status !== Order::STATUS_COMPLETED) {
            return $this->fail([422, '仅已完成的订单可结算佣金']);
        }
        if ($order->status !== 0)
            return $this->fail([400, '只能对待支付的订单进行操作']);

        $orderService = new OrderService($order);
        if (!$orderService->paid('manual_operation')) {
            return $this->fail([500, '更新失败']);
        }
        return $this->success(true);
    }

    public function cancel(Request $request)
    {
        $order = Order::where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        if (isset($params['commission_status']) && in_array((int) $params['commission_status'], [1, 2], true) && (int) $order->status !== Order::STATUS_COMPLETED) {
            return $this->fail([422, '仅已完成的订单可结算佣金']);
        }
        if ($order->status !== 0)
            return $this->fail([400, '只能对待支付的订单进行操作']);

        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            return $this->fail([400, '更新失败']);
        }
        return $this->success(true);
    }

    public function update(OrderUpdate $request)
    {
        $params = $request->only([
            'commission_status'
        ]);

        $order = Order::where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        if (isset($params['commission_status']) && in_array((int) $params['commission_status'], [1, 2], true) && (int) $order->status !== Order::STATUS_COMPLETED) {
            return $this->fail([422, '仅已完成的订单可结算佣金']);
        }

        try {
            $order->update($params);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '更新失败']);
        }

        return $this->success(true);
    }

    public function assign(OrderAssign $request)
    {
        $plan = Plan::find($request->input('plan_id'));
        $user = User::byEmail($request->input('email'))->first();

        if (!$user) {
            return $this->fail([400202, '该用户不存在']);
        }

        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        $userService = new UserService();
        try {
            DB::beginTransaction();
            $user = User::lockForUpdate()->findOrFail($user->id);
            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                DB::rollBack();
                return $this->fail([400, '该用户还有待支付的订单，无法分配']);
            }
            $order = new Order();
            $orderService = new OrderService($order);
            $order->user_id = $user->id;
            $order->plan_id = $plan->id;
            $period = $request->input('period');
            $order->period = PlanService::getPeriodKey((string) $period);
            $order->trade_no = Helper::guid();
            $order->total_amount = (int) round((float) $request->input('total_amount'));

            if (PlanService::getPeriodKey((string) $order->period) === Plan::PERIOD_RESET_TRAFFIC) {
                $order->type = Order::TYPE_RESET_TRAFFIC;
            } else if ($user->plan_id !== NULL && $order->plan_id !== $user->plan_id) {
                $order->type = Order::TYPE_UPGRADE;
            } else if (($user->expired_at === null || $user->expired_at > now()->timestamp) && $order->plan_id == $user->plan_id) {
                $order->type = Order::TYPE_RENEWAL;
            } else {
                $order->type = Order::TYPE_NEW_PURCHASE;
            }

            $orderService->setInvite($user);

            if (!$order->save()) {
                DB::rollBack();
                return $this->fail([500, '订单创建失败']);
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->success($order->trade_no);
    }
}
