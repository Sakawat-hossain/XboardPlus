<?php
namespace Tests\Integration;

use App\Models\{User, Server};
use App\Jobs\{NodeUserSyncJob, TrafficFetchJob};
use Illuminate\Support\Facades\{Artisan, Cache, DB, Redis};

/** Opt-in integration suite: requires disposable MySQL and real Redis. */
class LinuxRuntimeTest extends \Illuminate\Foundation\Testing\TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'xboardplus_integration') {
            throw new \RuntimeException('Integration tests require the disposable xboardplus_integration MySQL database.');
        }
        return $app;
    }

    public function test_real_database_queue_redis_and_traffic_pipeline(): void
    {
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $this->assertSame('database', config('queue.default'));
        $key = 'integration:' . bin2hex(random_bytes(8));
        Cache::put($key, 'roundtrip', 30);
        $this->assertSame('roundtrip', Cache::get($key));
        Cache::forget($key);

        $user = User::create([
            'email' => 'runtime@example.test', 'password' => bcrypt('integration-test-password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => bin2hex(random_bytes(16)),
            'transfer_enable' => 1073741824, 'u' => 0, 'd' => 0,
        ]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'node_sync')->count());
        $this->assertSame(0, Artisan::call('queue:work', ['--queue' => 'node_sync', '--once' => true, '--tries' => 1]));
        $this->assertSame(0, DB::table('jobs')->where('queue', 'node_sync')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $server = Server::create([
            'name' => 'integration-node', 'type' => 'vless', 'host' => '127.0.0.1',
            'port' => 24443, 'server_port' => 24443, 'rate' => 1, 'group_ids' => [],
            'protocol_settings' => ['tls' => 0, 'flow' => '', 'tls_settings' => [], 'network' => 'tcp'],
        ]);
        $token = bin2hex(random_bytes(24));
        admin_setting(['server_token' => $token, 'server_ws_enable' => 0]);
        $this->postJson('/api/v2/server/report', [
            'token' => $token, 'node_id' => $server->id,
            'traffic' => [(string) $user->id => [1234, 5678]],
        ])->assertOk()->assertJson(['data' => true]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'traffic_fetch')->count());
        $this->assertSame(0, Artisan::call('queue:work', ['--queue' => 'traffic_fetch', '--once' => true, '--tries' => 1]));
        $this->assertSame(1234, (int) $user->fresh()->u);
        $this->assertSame(5678, (int) $user->fresh()->d);
        $this->assertTrue((bool) Redis::sismember('traffic:pending_check', $user->id));
        Redis::srem('traffic:pending_check', $user->id);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_simultaneous_cancellations_refund_once_on_mysql(): void
    {
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $user = User::withoutEvents(fn () => User::create([
            'email' => 'concurrency@example.test', 'password' => bcrypt('test-password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => bin2hex(random_bytes(16)), 'balance' => 0,
        ]));
        $order = \App\Models\Order::create([
            'user_id' => $user->id, 'plan_id' => 1, 'type' => 1, 'period' => 'monthly',
            'trade_no' => bin2hex(random_bytes(16)), 'total_amount' => 0, 'balance_amount' => 1000, 'status' => 0,
        ]);
        $deadline = microtime(true) + 1.5;
        $code = 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; '
            . '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
            . '$order=App\\Models\\Order::findOrFail(' . $order->id . '); '
            . 'while(microtime(true) < ' . $deadline . ') usleep(1000); '
            . 'exit((new App\\Services\\OrderService($order))->cancel() ? 0 : 1);';
        $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'xboardplus_integration', 'CACHE_PREFIX' => 'xboardplus_integration_'];
        $first = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code], base_path(), $environment, null, 15);
        $second = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code], base_path(), $environment, null, 15);
        $first->start(); $second->start();
        $this->assertSame(0, $first->wait(), $first->getErrorOutput());
        $this->assertSame(0, $second->wait(), $second->getErrorOutput());
        $this->assertSame(1000, (int) $user->fresh()->balance);
        $this->assertSame(2, (int) $order->fresh()->status);
    }

    private function childProcess(string $body): \Symfony\Component\Process\Process
    {
        $bootstrap = 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; '
            . '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); ';
        return new \Symfony\Component\Process\Process([PHP_BINARY,'-r',$bootstrap.$body],base_path(),[
            'APP_ENV'=>'testing','APP_KEY'=>(string)config('app.key'),'DB_CONNECTION'=>'mysql','DB_DATABASE'=>'xboardplus_integration','CACHE_PREFIX'=>'xboardplus_integration_',
        ],null,20);
    }

    public function test_concurrent_checkouts_call_gateway_once(): void
    {
        $this->assertSame(0,Artisan::call('migrate:fresh',['--force'=>true]));
        $user=User::withoutEvents(fn()=>User::create(['email'=>'checkout-race@example.test','password'=>bcrypt('test-password'),'uuid'=>(string)\Illuminate\Support\Str::uuid(),'token'=>bin2hex(random_bytes(16))]));
        $order=\App\Models\Order::create(['user_id'=>$user->id,'plan_id'=>1,'type'=>1,'period'=>'monthly','trade_no'=>bin2hex(random_bytes(16)),'total_amount'=>1000,'status'=>0]);
        $payment=\App\Models\Payment::create(['uuid'=>bin2hex(random_bytes(16)),'payment'=>'Test','name'=>'Test','enable'=>1,'config'=>[]]);
        $marker=tempnam(sys_get_temp_dir(),'xboardplus-checkout-');
        try {
            $code='$app->bind(App\\Services\\PaymentService::class,fn()=>new class extends App\\Services\\PaymentService {'
                .'public function __construct(){} public function pay($order){file_put_contents('.var_export($marker,true).',"gateway\\n",FILE_APPEND|LOCK_EX);usleep(500000);return ["type"=>1,"data"=>"test-session"];}}); '
                .'try{$app->make(App\\Services\\OrderCheckoutService::class)->checkout('.$user->id.','.var_export($order->trade_no,true).','.$payment->id.');exit(0);}'
                .'catch(App\\Exceptions\\ApiException $e){exit($e->getCode()===409?10:20);}';
            $a=$this->childProcess($code);$b=$this->childProcess($code);$a->start();$b->start();
            $codes=[$a->wait(),$b->wait()];
            $this->assertContains(0,$codes);
            foreach($codes as $code)$this->assertContains($code,[0,10]);
            $this->assertSame(1,substr_count(file_get_contents($marker),'gateway'));
            $this->assertSame(1,DB::table('order_checkout_attempts')->count());
        } finally {unlink($marker);}
    }

    public function test_concurrent_installers_create_one_administrator(): void
    {
        $this->assertSame(0,Artisan::call('migrate:fresh',['--force'=>true]));
        $code='try{$app->make(App\\Services\\FirstAdminService::class)->create("admin@example.test","long-test-password");exit(0);}'
            .'catch(RuntimeException $e){exit(10);}';
        $a=$this->childProcess($code);$b=$this->childProcess($code);$a->start();$b->start();
        $codes=[$a->wait(),$b->wait()];sort($codes);
        $this->assertSame([0,10],$codes);
        $this->assertSame(1,User::where('is_admin',1)->count());
    }

    public function test_idempotent_report_id_replay_and_node_sync_retry_on_mysql_redis(): void
    {
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));

        $group = new \App\Models\ServerGroup();
        $group->name = 'Int Group';
        $group->save();

        $user = User::withoutEvents(fn () => User::create([
            'email' => 'durable-int@example.test',
            'password' => bcrypt('integration-password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => $group->id,
            'expired_at' => time() + 3600,
            'transfer_enable' => 1073741824,
            'u' => 0,
            'd' => 0,
        ]));
        $server = Server::create([
            'name' => 'durable-node',
            'type' => 'vless',
            'host' => '127.0.0.1',
            'port' => 24443,
            'server_port' => 24443,
            'rate' => 2,
            'group_ids' => [(string) $group->id],
            'enabled' => true,
        ]);
        $token = bin2hex(random_bytes(24));
        admin_setting(['server_token' => $token, 'server_ws_enable' => 0]);

        $reportId = 'int-rep-' . bin2hex(random_bytes(8));
        $payload = [
            'token' => $token,
            'node_id' => $server->id,
            'report_id' => $reportId,
            'traffic' => [(string) $user->id => [1000, 2000]],
        ];

        // First submission + queue processing applies 2x rate once.
        $this->postJson('/api/v2/server/report', $payload)->assertOk();
        $this->assertSame(0, Artisan::call('queue:work', ['--queue' => 'traffic_fetch', '--once' => true, '--tries' => 1]));
        $this->assertSame(2000, (int) $user->fresh()->u);
        $this->assertSame(4000, (int) $user->fresh()->d);

        // Identical replay adds 0 bytes; conflicting payload returns 409.
        $this->postJson('/api/v2/server/report', $payload)->assertOk();
        $this->assertSame(2000, (int) $user->fresh()->u);

        $conflict = $payload;
        $conflict['traffic'] = [(string) $user->id => [9999, 2000]];
        $this->postJson('/api/v2/server/report', $conflict)->assertStatus(409);

        // Durable node sync retry over Redis marks delivery failed/retryable when node is WS-alive but no Workerman subscriber is attached.
        \App\Services\NodeSyncService::persistUserDeliveries($user->id, [$group->id], 'add');
        Cache::put("node_ws_alive:{$server->id}", true, 60);
        $summary = \App\Services\NodeSyncService::deliverPending($user->id);
        $this->assertSame(1, $summary['targeted']);
        $this->assertSame(1, $summary['failed']);
        $delivery = \App\Models\NodeSyncDelivery::where('user_id', $user->id)
            ->where('node_id', $server->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(\App\Models\NodeSyncDelivery::STATUS_FAILED, $delivery->status);
        $this->assertStringContainsString('No active WebSocket subscriber', (string) $delivery->last_error);
    }
}
