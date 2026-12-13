<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RelayControlTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    public function test_heartbeat_is_scoped_and_reports_agent_state(): void
    {
        DB::table('relay_agents')->insert(['id' => 'entry', 'token_hash' => hash('sha256', 'sample')]);
        $sample = ['id' => 'entry', 'listener' => '127.0.0.1:24443', 'applied_revision' => 0, 'connections' => 2];
        $url = '/api/v2/relay/heartbeat';
        $this->postJson($url, $sample)->assertUnauthorized();
        $this->withToken('wrong')->postJson($url, $sample)->assertUnauthorized();
        $this->withToken('sample')->postJson($url, $sample)->assertOk()->assertExactJson(['revision' => 1, 'enabled' => false]);
        $this->assertDatabaseHas('relay_agents', ['id' => 'entry', 'connections' => 2]);
        $this->getJson('/api/v2/admin/relay/agents')->assertForbidden();

        // Reject invalid listener with whitespace and mismatched/invalid token hashes cleanly.
        $badListener = ['id' => 'entry', 'listener' => '127.0.0.1:24443 ;rm', 'applied_revision' => 0, 'connections' => 1];
        $this->withToken('sample')->postJson($url, $badListener)->assertStatus(422);
        $this->withToken('Sample')->postJson($url, $sample)->assertUnauthorized();
    }
}

