<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\StatController;
use App\Models\Plan;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\TrafficReport;
use App\Models\TrafficReportChunk;
use App\Models\User;
use App\Services\StatisticalService;
use App\Services\TrafficReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrafficReceiptAndStatsTest extends TestCase
{
    use RefreshDatabase;

    private function makeFixture(): array
    {
        $plan = Plan::create([
            'name' => 'Traffic Test Plan',
            'transfer_enable' => 10,
            'prices' => ['monthly' => 10],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
        ]);
        $user = User::withoutEvents(fn () => User::create([
            'email' => 'traffic-test@example.test',
            'password' => bcrypt('secret-password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $plan->id,
            'transfer_enable' => 10 * 1073741824,
            'u' => 0,
            'd' => 0,
        ]));
        $node = Server::create([
            'name' => 'Node 2x',
            'type' => 'vless',
            'host' => '127.0.0.1',
            'port' => 24443,
            'server_port' => 24443,
            'rate' => 2,
            'group_ids' => [],
            'enabled' => true,
        ]);
        admin_setting(['server_token' => 'traffic-token', 'server_ws_enable' => 0]);
        return [$user, $node];
    }

    public function test_idempotent_report_id_replay_does_not_double_count_and_conflict_returns_409(): void
    {
        [$user, $node] = $this->makeFixture();
        $reportId = 'rep-' . bin2hex(random_bytes(8));

        // 1. First submission applies rate=2x -> u=2000, d=4000.
        $this->postJson('/api/v2/server/report', [
            'token' => 'traffic-token',
            'node_id' => $node->id,
            'report_id' => $reportId,
            'traffic' => [(string) $user->id => [1000, 2000]],
        ])->assertOk()->assertJson(['data' => true]);

        $this->assertSame(2000, (int) $user->fresh()->u);
        $this->assertSame(4000, (int) $user->fresh()->d);

        // 2. Exact same report_id and traffic replayed -> zero double counting.
        $this->postJson('/api/v2/server/report', [
            'token' => 'traffic-token',
            'node_id' => $node->id,
            'report_id' => $reportId,
            'traffic' => [(string) $user->id => [1000, 2000]],
        ])->assertOk()->assertJson(['data' => true]);

        $this->assertSame(2000, (int) $user->fresh()->u);
        $this->assertSame(4000, (int) $user->fresh()->d);

        // 3. Same report_id with mutated payload -> HTTP 409 conflict and counters untouched.
        $this->postJson('/api/v2/server/report', [
            'token' => 'traffic-token',
            'node_id' => $node->id,
            'report_id' => $reportId,
            'traffic' => [(string) $user->id => [9999, 2000]],
        ])->assertStatus(409);

        $this->assertSame(2000, (int) $user->fresh()->u);
        $this->assertSame(4000, (int) $user->fresh()->d);
    }

    public function test_resume_traffic_reports_finishes_pending_chunk_and_reconciles_daily_stats(): void
    {
        [$user, $node] = $this->makeFixture();
        $today = TrafficReportService::panelStartOfDay();

        $report = TrafficReport::create([
            'source_key' => 'node:' . $node->id,
            'report_id' => 'crash-resume-1',
            'server_id' => $node->id,
            'server_type' => $node->type,
            'payload_hash' => hash('sha256', '{"' . $user->id . '":[500,500]}'),
            'server_rate' => 2.0,
            'accounting_date' => $today,
            'raw_u' => 500,
            'raw_d' => 500,
            'rated_u' => 1000,
            'rated_d' => 1000,
            'is_legacy' => false,
            'total_chunks' => 1,
            'completed_chunks' => 0,
            'status' => TrafficReport::STATUS_PROCESSING,
        ]);

        TrafficReportChunk::create([
            'traffic_report_id' => $report->id,
            'chunk_index' => 0,
            'traffic' => [(string) $user->id => [500, 500]],
            'raw_u' => 500,
            'raw_d' => 500,
            'rated_u' => 1000,
            'rated_d' => 1000,
            'status' => TrafficReportChunk::STATUS_FAILED,
            'attempts' => 1,
            'last_error' => 'Simulated worker crash',
        ]);

        $this->assertSame(0, Artisan::call('traffic:resume-reports'));

        $report->refresh();
        $this->assertSame(TrafficReport::STATUS_COMPLETED, $report->status);
        $this->assertSame(1, (int) $report->completed_chunks);
        $this->assertSame(1000, (int) $user->fresh()->u);
        $this->assertSame(1000, (int) $user->fresh()->d);

        // Verify daily stat rows align cleanly via reconciliation command.
        $this->assertSame(0, Artisan::call('traffic:reconcile'));
        $reconciliation = app(StatisticalService::class)->reconcileDailyTraffic($today);
        $this->assertSame(1000, (int) $reconciliation->receipt_raw_total);
        $this->assertSame(1000, (int) $reconciliation->stat_server_raw_total);
        $this->assertSame(2000, (int) $reconciliation->stat_user_rated_total);
        $this->assertFalse((bool) $reconciliation->flagged);
    }

    public function test_traffic_rank_respects_date_bounds_and_computes_zero_baseline_and_multiplier(): void
    {
        [$user, $node] = $this->makeFixture();
        $user2 = User::withoutEvents(fn () => User::create([
            'email' => 'user2-rank@example.test',
            'password' => bcrypt('secret-password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
        ]));

        $tz = (string) config('app.timezone', 'UTC');
        $curDay = Carbon::now($tz)->startOfDay()->timestamp;
        $prevDay = $curDay - 86400 * 3;
        $outOfRangeDay = $curDay - 86400 * 30;

        StatUser::create([
            'user_id' => $user->id,
            'server_rate' => 1.0,
            'u' => 1000,
            'd' => 1000,
            'record_type' => 'd',
            'record_at' => $curDay,
        ]);
        StatUser::create([
            'user_id' => $user->id,
            'server_rate' => 1.0,
            'u' => 500,
            'd' => 500,
            'record_type' => 'd',
            'record_at' => $prevDay,
        ]);
        // Out of range day must not leak into current or comparison window.
        StatUser::create([
            'user_id' => $user2->id,
            'server_rate' => 1.0,
            'u' => 99999,
            'd' => 0,
            'record_type' => 'd',
            'record_at' => $outOfRangeDay,
        ]);
        // User 2 with zero previous baseline in comparison window.
        StatUser::create([
            'user_id' => $user2->id,
            'server_rate' => 1.0,
            'u' => 1500,
            'd' => 0,
            'record_type' => 'd',
            'record_at' => $curDay,
        ]);

        $req = Request::create('/api/v2/admin/stat/getTrafficRank', 'GET', [
            'type' => 'user',
            'start_time' => $curDay - 86400,
            'end_time' => $curDay + 86399,
        ]);
        $res = app(StatController::class)->getTrafficRank($req);
        $items = collect($res['data'])->keyBy('id');

        $u1Rank = $items[(string) $user->id];
        $this->assertSame(2000, $u1Rank['value']);
        $this->assertSame(1000, $u1Rank['previousValue']);
        $this->assertFalse($u1Rank['is_zero_baseline']);
        $this->assertEquals(2.0, $u1Rank['growth_multiplier']);

        $u2Rank = $items[(string) $user2->id];
        $this->assertSame(1500, $u2Rank['value']);
        $this->assertSame(0, $u2Rank['previousValue']);
        $this->assertTrue($u2Rank['is_zero_baseline']);
        $this->assertNull($u2Rank['growth_multiplier']);
    }
}
