<?php
namespace App\Services;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Server;
use App\Models\Stat;
use App\Models\StatReconciliation;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\TrafficReport;
use App\Models\TrafficReportChunk;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class StatisticalService
{
    protected $userStats;
    protected $startAt;
    protected $endAt;
    protected $serverStats;
    protected $statServerKey;
    protected $statUserKey;
    protected $redis;

    protected function redis()
    {
        return $this->redis ??= Redis::connection();
    }

    public function setStartAt($timestamp)
    {
        $this->startAt = $timestamp;
        $this->statServerKey = "stat_server_{$this->startAt}";
        $this->statUserKey = "stat_user_{$this->startAt}";
    }

    public function setEndAt($timestamp)
    {
        $this->endAt = $timestamp;
    }

    /**
     * 生成统计报表
     */
    public function generateStatData(): array
    {
        $startAt = $this->startAt;
        $endAt = $this->endAt;
        if (!$startAt || !$endAt) {
            $tz = (string) config('app.timezone', 'UTC');
            $startAt = Carbon::now($tz)->startOfDay()->timestamp;
            $endAt = Carbon::now($tz)->startOfDay()->addDay()->timestamp;
        }
        $data = [];
        $data['order_count'] = Order::where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endAt)
            ->count();
        $data['order_total'] = Order::where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endAt)
            ->sum('total_amount');
        $data['paid_count'] = Order::where('paid_at', '>=', $startAt)
            ->where('paid_at', '<', $endAt)
            ->whereNotIn('status', [0, 2])
            ->count();
        $data['paid_total'] = Order::where('paid_at', '>=', $startAt)
            ->where('paid_at', '<', $endAt)
            ->whereNotIn('status', [0, 2])
            ->sum('total_amount');
        $commissionLogBuilder = CommissionLog::where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endAt);
        $data['commission_count'] = $commissionLogBuilder->count();
        $data['commission_total'] = $commissionLogBuilder->sum('get_amount');
        $data['register_count'] = User::where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endAt)
            ->count();
        $data['invite_count'] = User::where('created_at', '>=', $startAt)
            ->where('created_at', '<', $endAt)
            ->whereNotNull('invite_user_id')
            ->count();
        $data['transfer_used_total'] = StatServer::where('record_at', '>=', $startAt)
            ->where('record_at', '<', $endAt)
            ->where('record_type', 'd')
            ->select(DB::raw('SUM(u) + SUM(d) as total'))
            ->value('total') ?? 0;
        return $data;
    }

    /**
     * Reconcile daily raw server totals against rate-adjusted user totals and durable receipts.
     */
    public function reconcileDailyTraffic(?int $recordAt = null): StatReconciliation
    {
        $tz = (string) config('app.timezone', 'UTC');
        $recordAt = $recordAt !== null
            ? TrafficReportService::panelStartOfDay($recordAt)
            : Carbon::now($tz)->subDay()->startOfDay()->timestamp;

        $rawServerTotal = (int) (StatServer::where('record_at', $recordAt)
            ->where('record_type', 'd')
            ->select(DB::raw('COALESCE(SUM(u), 0) + COALESCE(SUM(d), 0) as total'))
            ->value('total') ?? 0);

        $ratedUserTotal = (int) (StatUser::where('record_at', $recordAt)
            ->where('record_type', 'd')
            ->select(DB::raw('COALESCE(SUM(u), 0) + COALESCE(SUM(d), 0) as total'))
            ->value('total') ?? 0);

        $reports = TrafficReport::where('accounting_date', $recordAt)->get();
        $completedReports = $reports->where('status', TrafficReport::STATUS_COMPLETED);
        $incompleteReports = $reports->where('status', '!=', TrafficReport::STATUS_COMPLETED)->count();

        $receiptRawTotal = (int) $completedReports->sum(fn ($r) => (int) $r->raw_u + (int) $r->raw_d);
        $receiptRatedTotal = (int) $completedReports->sum(fn ($r) => (int) $r->rated_u + (int) $r->rated_d);
        $expectedRatedFromRaw = (int) $completedReports->sum(
            fn ($r) => (int) round(((int) $r->raw_u + (int) $r->raw_d) * (float) $r->server_rate)
        );

        $reportIds = $completedReports->pluck('id')->all();
        $entryCount = 0;
        if (!empty($reportIds)) {
            $chunks = TrafficReportChunk::whereIn('traffic_report_id', $reportIds)->get(['payload']);
            foreach ($chunks as $chunk) {
                $entryCount += is_array($chunk->payload) ? count($chunk->payload) : 0;
            }
        }
        // Each rounded user entry with a fractional server rate can introduce up to 2 bytes (u + d) rounding variance vs aggregate raw * rate.
        $toleranceBytes = max(2, $entryCount * 2);

        $diffRaw = $rawServerTotal - $receiptRawTotal;
        $diffRated = $ratedUserTotal - $receiptRatedTotal;
        $diffCross = abs($ratedUserTotal - $expectedRatedFromRaw);

        $notes = [];
        if ($incompleteReports > 0) {
            $notes[] = "Incomplete receipts: {$incompleteReports}";
        }
        if ($diffRaw !== 0) {
            $notes[] = "Raw server total mismatch ({$diffRaw} bytes)";
        }
        if ($diffRated !== 0) {
            $notes[] = "Rated user total vs receipts mismatch ({$diffRated} bytes)";
        }
        if ($diffCross > $toleranceBytes) {
            $notes[] = "Cross-table raw*rate mismatch ({$diffCross} > tolerance {$toleranceBytes})";
        }

        $flagged = !empty($notes);
        $now = now()->timestamp;

        return StatReconciliation::updateOrCreate(
            ['record_at' => $recordAt],
            [
                'raw_server_total' => $rawServerTotal,
                'receipt_raw_total' => $receiptRawTotal,
                'rated_user_total' => $ratedUserTotal,
                'receipt_rated_total' => $receiptRatedTotal,
                'diff_raw' => $diffRaw,
                'diff_rated' => $diffRated,
                'tolerance_bytes' => $toleranceBytes,
                'flagged' => $flagged,
                'notes' => empty($notes) ? null : implode('; ', $notes),
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
    }

    /**
     * 往服务器报表缓存正追加流量使用数据
     */
    public function statServer($serverId, $serverType, $u, $d)
    {
        $u_menber = "{$serverType}_{$serverId}_u"; //储存上传流量的集合成员
        $d_menber = "{$serverType}_{$serverId}_d"; //储存下载流量的集合成员
        $this->redis()->zincrby($this->statServerKey, $u, $u_menber);
        $this->redis()->zincrby($this->statServerKey, $d, $d_menber);
    }

    /**
     * 追加用户使用流量
     */
    public function statUser($rate, $userId, $u, $d)
    {
        $u_menber = "{$rate}_{$userId}_u"; //储存上传流量的集合成员
        $d_menber = "{$rate}_{$userId}_d"; //储存下载流量的集合成员
        $this->redis()->zincrby($this->statUserKey, $u, $u_menber);
        $this->redis()->zincrby($this->statUserKey, $d, $d_menber);
    }

    /**
     * 获取指定用户的流量使用情况
     */
    public function getStatUserByUserID(int|string $userId): array
    {

        $stats = [];
        $statsUser = $this->redis()->zrange($this->statUserKey, 0, -1, true);
        foreach ($statsUser as $member => $value) {
            list($rate, $uid, $type) = explode('_', $member);
            if (intval($uid) !== intval($userId))
                continue;
            $key = "{$rate}_{$uid}";
            $stats[$key] = $stats[$key] ?? [
                'record_at' => $this->startAt,
                'server_rate' => number_format((float) $rate, 2, '.', ''),
                'u' => 0,
                'd' => 0,
                'user_id' => intval($userId),
            ];
            $stats[$key][$type] += $value;
        }
        return array_values($stats);
    }

    /**
     * 获取缓存中的用户报表
     */
    public function getStatUser()
    {
        $stats = [];
        $statsUser = $this->redis()->zrange($this->statUserKey, 0, -1, true);
        foreach ($statsUser as $member => $value) {
            list($rate, $uid, $type) = explode('_', $member);
            $key = "{$rate}_{$uid}";
            $stats[$key] = $stats[$key] ?? [
                'record_at' => $this->startAt,
                'server_rate' => $rate,
                'u' => 0,
                'd' => 0,
                'user_id' => intval($uid),
            ];
            $stats[$key][$type] += $value;
        }
        return array_values($stats);
    }


    /**
     * Retrieve server statistics from Redis cache.
     *
     * @return array<int, array{server_id: int, server_type: string, u: float, d: float}>
     */
    public function getStatServer(): array
    {
        /** @var array<string, array{server_id: int, server_type: string, u: float, d: float}> $stats */
        $stats = [];
        $statsServer = $this->redis()->zrange($this->statServerKey, 0, -1, true);

        foreach ($statsServer as $member => $value) {
            $parts = explode('_', $member);
            if (count($parts) !== 3) {
                continue; // Skip malformed members
            }
            [$serverType, $serverId, $type] = $parts;

            if (!in_array($type, ['u', 'd'], true)) {
                continue; // Skip invalid types
            }

            $key = "{$serverType}_{$serverId}";
            if (!isset($stats[$key])) {
                $stats[$key] = [
                    'server_id' => (int) $serverId,
                    'server_type' => $serverType,
                    'u' => 0.0,
                    'd' => 0.0,
                ];
            }
            $stats[$key][$type] += (float) $value;
        }

        return array_values($stats);
    }

    /**
     * 清除用户报表缓存数据
     */
    public function clearStatUser()
    {
        $this->redis()->del($this->statUserKey);
    }

    /**
     * 清除服务器报表缓存数据
     */
    public function clearStatServer()
    {
        $this->redis()->del($this->statServerKey);
    }

    public function getStatRecord($type)
    {
        switch ($type) {
            case "paid_total": {
                return Stat::select([
                    '*',
                    DB::raw('paid_total / 100 as paid_total')
                ])
                    ->where('record_at', '>=', $this->startAt)
                    ->where('record_at', '<', $this->endAt)
                    ->orderBy('record_at', 'ASC')
                    ->get();
            }
            case "commission_total": {
                return Stat::select([
                    '*',
                    DB::raw('commission_total / 100 as commission_total')
                ])
                    ->where('record_at', '>=', $this->startAt)
                    ->where('record_at', '<', $this->endAt)
                    ->orderBy('record_at', 'ASC')
                    ->get();
            }
            case "register_count": {
                return Stat::where('record_at', '>=', $this->startAt)
                    ->where('record_at', '<', $this->endAt)
                    ->orderBy('record_at', 'ASC')
                    ->get();
            }
        }
    }

    public function getRanking($type, $limit = 20)
    {
        switch ($type) {
            case 'server_traffic_rank': {
                return $this->buildServerTrafficRank($limit);
            }
            case 'user_consumption_rank': {
                return $this->buildUserConsumptionRank($limit);
            }
            case 'invite_rank': {
                return $this->buildInviteRank($limit);
            }
        }
    }

    /**
     * 获取指定日期范围内的节点流量排行
     * @param mixed ...$times 可选值：'today', 'tomorrow', 'last_week'，或指定日期范围，格式：timestamp
     * @return array
     */

    public static function getServerRank(...$times)
    {
        $startAt = 0;
        $endAt = Carbon::tomorrow()->endOfDay()->timestamp;

        if (count($times) == 1) {
            switch ($times[0]) {
                case 'today':
                    $startAt = Carbon::today()->startOfDay()->timestamp;
                    $endAt = Carbon::today()->endOfDay()->timestamp;
                    break;
                case 'yesterday':
                    $startAt = Carbon::yesterday()->startOfDay()->timestamp;
                    $endAt = Carbon::yesterday()->endOfDay()->timestamp;
                    break;
                case 'last_week':
                    $startAt = Carbon::now()->subWeek()->startOfWeek()->timestamp;
                    $endAt = Carbon::now()->endOfDay()->timestamp;
                    break;
            }
        } else if (count($times) == 2) {
            $startAt = $times[0];
            $endAt = $times[1];
        }

        $statistics = Server::whereHas(
            'stats',
            function ($query) use ($startAt, $endAt) {
                $query->where('record_at', '>=', $startAt)
                    ->where('record_at', '<', $endAt)
                    ->where('record_type', 'd');
            }
        )
            ->withSum(['stats as u' => function ($query) use ($startAt, $endAt) {
                $query->where('record_at', '>=', $startAt)
                    ->where('record_at', '<', $endAt)
                    ->where('record_type', 'd');
            }], 'u')
            ->withSum(['stats as d' => function ($query) use ($startAt, $endAt) {
                $query->where('record_at', '>=', $startAt)
                    ->where('record_at', '<', $endAt)
                    ->where('record_type', 'd');
            }], 'd')
            ->get()
            ->map(function ($item) {
                return [
                    'server_name' => optional($item->parent)->name ?? $item->name,
                    'server_id' => $item->id,
                    'server_type' => $item->type,
                    'u' => (int) $item->u,
                    'd' => (int) $item->d,
                    'total' => (int) $item->u + (int) $item->d,
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->toArray();
        return $statistics;
    }

    private function buildInviteRank($limit)
    {
        $stats = User::select([
            'invite_user_id',
            DB::raw('count(*) as count')
        ])
            ->where('created_at', '>=', $this->startAt)
            ->where('created_at', '<', $this->endAt)
            ->whereNotNull('invite_user_id')
            ->groupBy('invite_user_id')
            ->orderBy('count', 'DESC')
            ->limit($limit)
            ->get();

        $users = User::whereIn('id', $stats->pluck('invite_user_id')->toArray())->get()->keyBy('id');
        foreach ($stats as $k => $v) {
            if (!isset($users[$v['invite_user_id']]))
                continue;
            $stats[$k]['email'] = $users[$v['invite_user_id']]['email'];
        }
        return $stats;
    }

    private function buildUserConsumptionRank($limit)
    {
        $stats = StatUser::select([
            'user_id',
            DB::raw('sum(u) as u'),
            DB::raw('sum(d) as d'),
            DB::raw('sum(u) + sum(d) as total')
        ])
            ->where('record_at', '>=', $this->startAt)
            ->where('record_at', '<', $this->endAt)
            ->where('record_type', 'd')
            ->groupBy('user_id')
            ->orderBy('total', 'DESC')
            ->limit($limit)
            ->get();
        $users = User::whereIn('id', $stats->pluck('user_id')->toArray())->get()->keyBy('id');
        foreach ($stats as $k => $v) {
            if (!isset($users[$v['user_id']]))
                continue;
            $stats[$k]['email'] = $users[$v['user_id']]['email'];
        }
        return $stats;
    }

    private function buildServerTrafficRank($limit)
    {
        return StatServer::select([
            'server_id',
            'server_type',
            DB::raw('sum(u) as u'),
            DB::raw('sum(d) as d'),
            DB::raw('sum(u) + sum(d) as total')
        ])
            ->where('record_at', '>=', $this->startAt)
            ->where('record_at', '<', $this->endAt)
            ->where('record_type', 'd')
            ->groupBy('server_id', 'server_type')
            ->orderBy('total', 'DESC')
            ->limit($limit)
            ->get();
    }
}
