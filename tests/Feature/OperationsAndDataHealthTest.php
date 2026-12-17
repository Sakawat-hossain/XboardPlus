<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\Server\MachineController;
use App\Http\Controllers\V2\Admin\SystemController;
use App\Models\AdminAuditLog;
use App\Models\NodeEnrollmentToken;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class OperationsAndDataHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_log_preserves_usage_stats_by_default_and_prunes_with_flag(): void
    {
        $oldTs = strtotime('-4 month');
        $statUser = StatUser::create([
            'user_id' => 1,
            'server_rate' => 1.0,
            'u' => 100,
            'd' => 200,
            'record_type' => 'd',
            'record_at' => $oldTs,
        ]);
        $statServer = StatServer::create([
            'server_id' => 1,
            'server_type' => 'vless',
            'u' => 100,
            'd' => 200,
            'record_type' => 'd',
            'record_at' => $oldTs,
        ]);
        $oldAudit = AdminAuditLog::create([
            'admin_id' => 1,
            'action' => 'old.op',
            'method' => 'POST',
            'uri' => '/admin/old',
            'ip' => '127.0.0.1',
            'created_at' => $oldTs,
            'updated_at' => $oldTs,
        ]);

        // Default reset:log preserves historical StatUser/StatServer rows while pruning old audit log.
        $this->assertSame(0, Artisan::call('reset:log'));
        $this->assertDatabaseHas('v2_stat_user', ['id' => $statUser->id]);
        $this->assertDatabaseHas('v2_stat_server', ['id' => $statServer->id]);
        $this->assertDatabaseMissing('v2_admin_audit_log', ['id' => $oldAudit->id]);

        // Explicit --prune-stats removes old StatUser/StatServer rows.
        $this->assertSame(0, Artisan::call('reset:log', ['--prune-stats' => true]));
        $this->assertDatabaseMissing('v2_stat_user', ['id' => $statUser->id]);
        $this->assertDatabaseMissing('v2_stat_server', ['id' => $statServer->id]);
    }

    public function test_data_health_prune_sessions_and_verify_deployment(): void
    {
        $user = User::withoutEvents(fn () => User::create([
            'email' => 'ops@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'invite_user_id' => 99999,
        ]));

        PersonalAccessToken::forceCreate([
            'tokenable_type' => User::class,
            'tokenable_id' => $user->id,
            'name' => 'stale-token',
            'token' => hash('sha256', 'stale-token-plain'),
            'abilities' => ['*'],
            'created_at' => now()->subDays(120),
            'updated_at' => now()->subDays(120),
        ]);

        $summary = app(SystemController::class)->dataHealth(Request::create('/dataHealth', 'GET'))->getData(true);
        $this->assertSame(1, $summary['data']['counts']['missing_inviters']);
        $this->assertSame(1, $summary['data']['counts']['aging_sessions']);

        // Dry run keeps token; actual prune deletes it and creates an audit entry.
        $this->assertSame(0, Artisan::call('sessions:prune', ['--days' => 90, '--dry-run' => true]));
        $this->assertSame(1, DB::table('personal_access_tokens')->count());

        $this->assertSame(0, Artisan::call('sessions:prune', ['--days' => 90]));
        $this->assertSame(0, DB::table('personal_access_tokens')->count());

        // verify-deployment runs cleanly (warnings allowed without --strict).
        $this->assertSame(0, Artisan::call('xboardplus:verify-deployment'));
    }

    public function test_single_use_machine_enrollment_token_and_capability_tracking(): void
    {
        $machine = ServerMachine::create([
            'name' => 'Edge Machine 1',
            'token' => 'machine-secret-token-value',
            'is_active' => true,
        ]);
        $node = Server::create([
            'name' => 'Node On Machine',
            'type' => 'vless',
            'host' => '127.0.0.1',
            'port' => 24443,
            'server_port' => 24443,
            'rate' => 1,
            'machine_id' => $machine->id,
            'enabled' => true,
        ]);

        // Admin requests ephemeral install command.
        $cmdResp = app(MachineController::class)->installCommand(Request::create('/installCommand', 'GET', [
            'id' => $machine->id,
        ]))->getData(true);
        $this->assertNotEmpty($cmdResp['data']['enrollment_expires_at']);
        $cmd = $cmdResp['data']['command'];
        $this->assertStringContainsString('--enroll-token', $cmd);
        $this->assertStringNotContainsString($machine->token, $cmd);

        preg_match('/--enroll-token\s+[\'"]?([a-zA-Z0-9_-]+)[\'"]?/', $cmd, $m);
        $enrollPlain = $m[1] ?? '';
        $this->assertNotSame('', $enrollPlain);

        // First exchange succeeds; second attempt fails with 403.
        $this->postJson('/api/v2/server/machine/enroll', [
            'machine_id' => $machine->id,
            'enroll_token' => $enrollPlain,
        ])->assertOk()->assertJson([
            'machine_id' => $machine->id,
            'token' => $machine->token,
        ]);

        $this->postJson('/api/v2/server/machine/enroll', [
            'machine_id' => $machine->id,
            'enroll_token' => $enrollPlain,
        ])->assertStatus(403);

        // Expired token also fails with 403.
        $expiredPlain = Str::random(32);
        NodeEnrollmentToken::create([
            'machine_id' => $machine->id,
            'token_hash' => hash('sha256', $expiredPlain),
            'expires_at' => now()->subMinute()->timestamp,
        ]);
        $this->postJson('/api/v2/server/machine/enroll', [
            'machine_id' => $machine->id,
            'enroll_token' => $expiredPlain,
        ])->assertStatus(403);

        // Handshake captures agent version + capabilities and surfaces them in nodeCompatibility().
        $this->withHeaders([
            'X-XboardPlus-Agent-Version' => 'v1.2.3',
            'X-XboardPlus-Capabilities' => 'report_id,sync_ack,device_leases',
        ])->postJson('/api/v2/server/handshake', [
            'machine_id' => $machine->id,
            'token' => $machine->token,
            'node_id' => $node->id,
        ])->assertOk();

        $node->refresh();
        $this->assertSame('v1.2.3', $node->agent_version);
        $this->assertTrue((bool) $node->supports_report_id);
        $this->assertTrue((bool) $node->supports_sync_ack);
        $this->assertTrue((bool) $node->supports_device_leases);

        $compat = app(SystemController::class)->nodeCompatibility()->getData(true);
        $this->assertCount(1, $compat['data']['nodes']);
        $this->assertSame('v1.2.3', $compat['data']['nodes'][0]['agent_version']);
        $this->assertTrue($compat['data']['nodes'][0]['supports_sync_ack']);
        $this->assertCount(1, $compat['data']['machines']);
    }
}
