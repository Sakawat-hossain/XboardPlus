<?php

namespace App\Services;

use App\Jobs\ProcessTrafficChunkJob;
use App\Models\PendingQuotaCheck;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\TrafficReport;
use App\Models\TrafficReportChunk;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class TrafficReportService
{
    public const CHUNK_SIZE = 1000;

    /**
     * Normalize incoming per-user traffic map into [int_uid => [int_u, int_d]] sorted by UID.
     */
    public static function normalizeTraffic(array $rawTraffic): array
    {
        $normalized = [];
        foreach ($rawTraffic as $uid => $pair) {
            if (!is_int($uid) && !(is_string($uid) && ctype_digit($uid))) {
                continue;
            }
            $uidInt = (int) $uid;
            if ($uidInt <= 0 || !is_array($pair) || count($pair) !== 2) {
                continue;
            }
            if (!is_numeric($pair[0]) || !is_numeric($pair[1])) {
                continue;
            }
            $u = (int) round((float) $pair[0]);
            $d = (int) round((float) $pair[1]);
            if ($u < 0 || $d < 0) {
                continue;
            }
            $normalized[$uidInt] = [$u, $d];
        }

        ksort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    /**
     * Return panel-local start-of-day timestamp.
     */
    public static function panelStartOfDay(?int $timestamp = null): int
    {
        $tz = (string) config('app.timezone', 'UTC');
        $dt = $timestamp !== null
            ? Carbon::createFromTimestamp($timestamp, $tz)
            : Carbon::now($tz);
        return $dt->startOfDay()->timestamp;
    }

    /**
     * Persist a durable traffic receipt and dispatch chunk processing jobs.
     *
     * @return array{accepted: bool, duplicate: bool, conflict: bool, report: ?TrafficReport, chunk_ids: array<int,int>}
     */
    public function ingest(Server $server, array $rawTraffic, ?string $reportId = null, ?string $sourceKey = null): array
    {
        $normalized = self::normalizeTraffic($rawTraffic);
        if (empty($normalized)) {
            return [
                'accepted' => true,
                'duplicate' => false,
                'conflict' => false,
                'report' => null,
                'chunk_ids' => [],
            ];
        }

        $reportId = $reportId !== null ? trim($reportId) : null;
        $isLegacy = ($reportId === null || $reportId === '');
        $effectiveReportId = $isLegacy ? ('legacy:' . (string) Str::uuid()) : substr($reportId, 0, 128);
        $effectiveSourceKey = substr(($sourceKey !== null && $sourceKey !== '') ? $sourceKey : ('node:' . $server->id), 0, 128);

        $canonicalPayload = json_encode($normalized, JSON_PRESERVE_ZERO_FRACTION);
        $payloadHash = hash('sha256', (string) $canonicalPayload);

        $serverArray = $server->toArray();
        $serverArray['rate'] = round((float) $server->getCurrentRate(), 4);
        [$filteredServer, , $filteredTraffic] = HookManager::filter('traffic.process.before', [$serverArray, $server->type, $normalized]);
        [$filteredServer, , $filteredTraffic] = HookManager::filter('traffic.before_process', [$filteredServer, $server->type, $filteredTraffic]);

        $filteredNormalized = self::normalizeTraffic(is_array($filteredTraffic) ? $filteredTraffic : $normalized);
        if (empty($filteredNormalized)) {
            $filteredNormalized = $normalized;
        }
        $rate = round((float) ($filteredServer['rate'] ?? $server->getCurrentRate()), 4);
        $accountingDate = self::panelStartOfDay();

        $chunks = array_chunk($filteredNormalized, self::CHUNK_SIZE, true);
        $rawU = 0;
        $rawD = 0;
        $ratedU = 0;
        $ratedD = 0;
        foreach ($filteredNormalized as [$u, $d]) {
            $rawU += $u;
            $rawD += $d;
            $ratedU += (int) round($u * $rate);
            $ratedD += (int) round($d * $rate);
        }

        $dispatchChunkIds = [];
        $result = DB::transaction(function () use (
            $server,
            $isLegacy,
            $effectiveSourceKey,
            $effectiveReportId,
            $payloadHash,
            $rate,
            $accountingDate,
            $rawU,
            $rawD,
            $ratedU,
            $ratedD,
            $chunks,
            &$dispatchChunkIds
        ) {
            if (!$isLegacy) {
                $existing = TrafficReport::where('source_key', $effectiveSourceKey)
                    ->where('report_id', $effectiveReportId)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->handleExistingReceipt($existing, $payloadHash, $dispatchChunkIds);
                }
            }

            try {
                $report = TrafficReport::create([
                    'source_key' => $effectiveSourceKey,
                    'report_id' => $effectiveReportId,
                    'server_id' => $server->id,
                    'server_type' => $server->type,
                    'payload_hash' => $payloadHash,
                    'server_rate' => $rate,
                    'accounting_date' => $accountingDate,
                    'raw_u' => $rawU,
                    'raw_d' => $rawD,
                    'rated_u' => $ratedU,
                    'rated_d' => $ratedD,
                    'is_legacy' => $isLegacy,
                    'total_chunks' => count($chunks),
                    'completed_chunks' => 0,
                    'status' => TrafficReport::STATUS_PENDING,
                ]);
            } catch (QueryException $e) {
                if (!$isLegacy) {
                    $existing = TrafficReport::where('source_key', $effectiveSourceKey)
                        ->where('report_id', $effectiveReportId)
                        ->lockForUpdate()
                        ->first();
                    if ($existing) {
                        return $this->handleExistingReceipt($existing, $payloadHash, $dispatchChunkIds);
                    }
                }
                throw $e;
            }

            foreach ($chunks as $idx => $chunkPayload) {
                $chunk = TrafficReportChunk::create([
                    'traffic_report_id' => $report->id,
                    'chunk_index' => $idx,
                    'payload' => $chunkPayload,
                    'status' => TrafficReportChunk::STATUS_PENDING,
                    'quota_enqueued' => false,
                ]);
                $dispatchChunkIds[] = $chunk->id;
            }

            return [
                'accepted' => true,
                'duplicate' => false,
                'conflict' => false,
                'report' => $report,
            ];
        }, 3);

        if (!$result['accepted']) {
            return array_merge($result, ['chunk_ids' => []]);
        }

        if (!$isLegacy && $server->exists && !$server->supports_report_id) {
            Server::where('id', $server->id)->update(['supports_report_id' => true]);
        }

        foreach ($dispatchChunkIds as $chunkId) {
            ProcessTrafficChunkJob::dispatch($chunkId);
        }

        $result['chunk_ids'] = $dispatchChunkIds;
        return $result;
    }

    protected function handleExistingReceipt(TrafficReport $existing, string $payloadHash, array &$dispatchChunkIds): array
    {
        if (!hash_equals($existing->payload_hash, $payloadHash)) {
            return [
                'accepted' => false,
                'duplicate' => false,
                'conflict' => true,
                'report' => $existing,
            ];
        }

        if ($existing->status !== TrafficReport::STATUS_COMPLETED) {
            $dispatchChunkIds = TrafficReportChunk::where('traffic_report_id', $existing->id)
                ->where('status', '!=', TrafficReportChunk::STATUS_COMPLETED)
                ->orderBy('chunk_index')
                ->pluck('id')
                ->all();
        }

        return [
            'accepted' => true,
            'duplicate' => true,
            'conflict' => false,
            'report' => $existing,
        ];
    }

    /**
     * Atomically apply one persisted chunk (user usage, StatUser, StatServer, Server totals, and durable pending quota).
     */
    public function processChunk(int $chunkId, ?callable $redisEnqueue = null): bool
    {
        $userIds = [];
        $needsRedisEnqueue = false;
        $reportId = null;

        DB::transaction(function () use ($chunkId, &$userIds, &$needsRedisEnqueue, &$reportId) {
            $chunk = TrafficReportChunk::where('id', $chunkId)->lockForUpdate()->first();
            if (!$chunk) {
                return;
            }
            $report = TrafficReport::where('id', $chunk->traffic_report_id)->lockForUpdate()->first();
            if (!$report) {
                return;
            }
            $reportId = $report->id;

            $payload = is_array($chunk->payload) ? $chunk->payload : [];
            $userIds = array_values(array_map('intval', array_keys($payload)));

            if ($chunk->status === TrafficReportChunk::STATUS_COMPLETED) {
                $needsRedisEnqueue = !$chunk->quota_enqueued && !empty($userIds);
                return;
            }

            $now = now()->timestamp;
            $rate = (float) $report->server_rate;
            $statRate = round($rate, 2);
            $accountingDate = (int) $report->accounting_date;

            $chunkRawU = 0;
            $chunkRawD = 0;

            foreach ($payload as $uid => $pair) {
                $uidInt = (int) $uid;
                $rawU = max(0, (int) ($pair[0] ?? 0));
                $rawD = max(0, (int) ($pair[1] ?? 0));
                $chunkRawU += $rawU;
                $chunkRawD += $rawD;

                $ratedU = (int) round($rawU * $rate);
                $ratedD = (int) round($rawD * $rate);

                User::where('id', $uidInt)->incrementEach(
                    ['u' => $ratedU, 'd' => $ratedD],
                    ['t' => $now]
                );

                $this->incrementStatUser($uidInt, $statRate, $accountingDate, $ratedU, $ratedD, $now);
                $this->ensurePendingQuotaCheck($uidInt, $report->id, $now);
            }

            $this->incrementStatServer(
                (int) $report->server_id,
                (string) $report->server_type,
                $accountingDate,
                $chunkRawU,
                $chunkRawD,
                $now
            );

            DB::table('v2_server')
                ->where('id', $report->server_id)
                ->incrementEach(
                    ['u' => $chunkRawU, 'd' => $chunkRawD],
                    ['updated_at' => now()]
                );

            $chunk->status = TrafficReportChunk::STATUS_COMPLETED;
            $chunk->applied_at = $now;
            $chunk->save();

            $completedCount = TrafficReportChunk::where('traffic_report_id', $report->id)
                ->where('status', TrafficReportChunk::STATUS_COMPLETED)
                ->count();
            $report->completed_chunks = $completedCount;
            if ($completedCount >= (int) $report->total_chunks) {
                $report->status = TrafficReport::STATUS_COMPLETED;
                $report->completed_at = $now;
                $report->last_error = null;
            } else {
                $report->status = TrafficReport::STATUS_PROCESSING;
            }
            $report->save();

            $needsRedisEnqueue = !empty($userIds);
        }, 3);

        if ($needsRedisEnqueue && !empty($userIds)) {
            $enqueue = $redisEnqueue ?? static fn (array $ids) => Redis::sadd('traffic:pending_check', ...$ids);
            try {
                $enqueue($userIds);
                TrafficReportChunk::where('id', $chunkId)->update([
                    'quota_enqueued' => true,
                    'updated_at' => now()->timestamp,
                ]);
            } catch (\Throwable $e) {
                if ($redisEnqueue !== null) {
                    throw $e;
                }
                Log::warning('Redis quota enqueue unavailable; durable pending quota row retained for recovery', [
                    'chunk_id' => $chunkId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return true;
    }

    /**
     * Legacy idempotent executor used when TrafficFetchJob is invoked directly.
     */
    public function applyLegacyFetchJob(
        string $receiptKey,
        array $serverData,
        array $data,
        string $protocol,
        int $timestamp,
        ?callable $redisEnqueue = null
    ): void {
        $serverId = (int) ($serverData['id'] ?? 0);
        $rate = round((float) ($serverData['rate'] ?? 1), 4);
        $normalized = self::normalizeTraffic($data);
        if (empty($normalized)) {
            return;
        }

        $sourceKey = 'legacy_job:' . $serverId . ':' . $protocol;
        $reportId = substr($receiptKey, 0, 128);
        $accountingDate = self::panelStartOfDay($timestamp > 0 ? $timestamp : null);
        $payloadHash = hash('sha256', (string) json_encode($normalized, JSON_PRESERVE_ZERO_FRACTION));

        $chunkId = DB::transaction(function () use (
            $sourceKey,
            $reportId,
            $serverId,
            $protocol,
            $payloadHash,
            $rate,
            $accountingDate,
            $normalized
        ) {
            $existing = TrafficReport::where('source_key', $sourceKey)
                ->where('report_id', $reportId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                $chunk = TrafficReportChunk::where('traffic_report_id', $existing->id)->first();
                return $chunk?->id;
            }

            $rawU = 0;
            $rawD = 0;
            $ratedU = 0;
            $ratedD = 0;
            foreach ($normalized as [$u, $d]) {
                $rawU += $u;
                $rawD += $d;
                $ratedU += (int) round($u * $rate);
                $ratedD += (int) round($d * $rate);
            }

            $report = TrafficReport::create([
                'source_key' => $sourceKey,
                'report_id' => $reportId,
                'server_id' => $serverId,
                'server_type' => $protocol,
                'payload_hash' => $payloadHash,
                'server_rate' => $rate,
                'accounting_date' => $accountingDate,
                'raw_u' => $rawU,
                'raw_d' => $rawD,
                'rated_u' => $ratedU,
                'rated_d' => $ratedD,
                'is_legacy' => true,
                'total_chunks' => 1,
                'completed_chunks' => 0,
                'status' => TrafficReport::STATUS_PENDING,
            ]);

            $chunk = TrafficReportChunk::create([
                'traffic_report_id' => $report->id,
                'chunk_index' => 0,
                'payload' => $normalized,
                'status' => TrafficReportChunk::STATUS_PENDING,
                'quota_enqueued' => false,
            ]);

            return $chunk->id;
        }, 3);

        if ($chunkId !== null) {
            $this->processChunk($chunkId, $redisEnqueue);
        }
    }

    /**
     * Resume any incomplete chunks left behind by worker restarts or Redis outages.
     */
    public function resumeIncompleteChunks(int $limit = 100): int
    {
        $chunks = TrafficReportChunk::where(function ($query) {
            $query->where('status', '!=', TrafficReportChunk::STATUS_COMPLETED)
                ->orWhere(function ($q) {
                    $q->where('status', TrafficReportChunk::STATUS_COMPLETED)
                        ->where('quota_enqueued', false);
                });
        })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $processed = 0;
        foreach ($chunks as $chunkId) {
            try {
                $this->processChunk((int) $chunkId);
                $processed++;
            } catch (\Throwable $e) {
                Log::warning('Failed to resume traffic chunk', [
                    'chunk_id' => $chunkId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        return $processed;
    }

    /**
     * Retain receipts longer than maximum node retry period (default 14 days).
     */
    public function pruneCompletedReceipts(int $retentionDays = 14): int
    {
        $cutoff = now()->subDays(max(7, $retentionDays))->timestamp;
        $reportIds = TrafficReport::where('status', TrafficReport::STATUS_COMPLETED)
            ->where('completed_at', '<', $cutoff)
            ->limit(500)
            ->pluck('id')
            ->all();
        if (empty($reportIds)) {
            return 0;
        }
        TrafficReportChunk::whereIn('traffic_report_id', $reportIds)->delete();
        return TrafficReport::whereIn('id', $reportIds)->delete();
    }

    protected function incrementStatUser(int $userId, float $rate, int $recordAt, int $u, int $d, int $now): void
    {
        $row = StatUser::where([
            'user_id' => $userId,
            'server_rate' => $rate,
            'record_at' => $recordAt,
            'record_type' => 'd',
        ])->lockForUpdate()->first();

        if ($row) {
            $row->u = (int) $row->u + $u;
            $row->d = (int) $row->d + $d;
            $row->updated_at = $now;
            $row->save();
            return;
        }

        try {
            StatUser::create([
                'user_id' => $userId,
                'server_rate' => $rate,
                'record_at' => $recordAt,
                'record_type' => 'd',
                'u' => $u,
                'd' => $d,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            $row = StatUser::where([
                'user_id' => $userId,
                'server_rate' => $rate,
                'record_at' => $recordAt,
                'record_type' => 'd',
            ])->lockForUpdate()->firstOrFail();
            $row->u = (int) $row->u + $u;
            $row->d = (int) $row->d + $d;
            $row->updated_at = $now;
            $row->save();
        }
    }

    protected function incrementStatServer(int $serverId, string $serverType, int $recordAt, int $u, int $d, int $now): void
    {
        $row = StatServer::where([
            'server_id' => $serverId,
            'server_type' => $serverType,
            'record_at' => $recordAt,
            'record_type' => 'd',
        ])->lockForUpdate()->first();

        if ($row) {
            $row->u = (int) $row->u + $u;
            $row->d = (int) $row->d + $d;
            $row->updated_at = $now;
            $row->save();
            return;
        }

        try {
            StatServer::create([
                'server_id' => $serverId,
                'server_type' => $serverType,
                'record_at' => $recordAt,
                'record_type' => 'd',
                'u' => $u,
                'd' => $d,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            $row = StatServer::where([
                'server_id' => $serverId,
                'server_type' => $serverType,
                'record_at' => $recordAt,
                'record_type' => 'd',
            ])->lockForUpdate()->firstOrFail();
            $row->u = (int) $row->u + $u;
            $row->d = (int) $row->d + $d;
            $row->updated_at = $now;
            $row->save();
        }
    }

    protected function ensurePendingQuotaCheck(int $userId, int $reportId, int $now): void
    {
        $existing = PendingQuotaCheck::where('user_id', $userId)->lockForUpdate()->first();
        if ($existing) {
            $existing->traffic_report_id = $reportId;
            $existing->updated_at = $now;
            $existing->save();
            return;
        }

        try {
            PendingQuotaCheck::create([
                'user_id' => $userId,
                'traffic_report_id' => $reportId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException) {
            // Concurrent chunk already queued this user ID.
        }
    }
}
