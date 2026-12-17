<?php
namespace Tests\Integration;
use App\Models\{User,Plan,Server,ServerGroup};
use App\Services\DeviceLeaseService;
use Illuminate\Support\Facades\{Artisan,Redis};
use Symfony\Component\Process\Process;

class DeviceLeaseIntegrationTest extends \Illuminate\Foundation\Testing\TestCase
{
 public function createApplication(){
  $app=require dirname(__DIR__,2).'/bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  if(config('database.default')!=='mysql'||config('database.connections.mysql.database')!=='xboardplus_integration')throw new \RuntimeException('Disposable integration database required');return $app;
 }
 private function fixture():array{
  $this->assertSame(0,Artisan::call('migrate:fresh',['--force'=>true]));
  $group=new ServerGroup;$group->name='Lease test';$group->save();
  $plan=Plan::create(['name'=>'Lease test','group_id'=>$group->id,'transfer_enable'=>1,'reset_traffic_method'=>2]);
  $user=new User;$user->forceFill(['id'=>random_int(100000,100000000),'email'=>'lease@example.test','password'=>bcrypt('test-password'),'uuid'=>(string)\Illuminate\Support\Str::uuid(),'token'=>bin2hex(random_bytes(16)),'group_id'=>$group->id,'plan_id'=>$plan->id,'expired_at'=>time()+600,'transfer_enable'=>1073741824,'device_limit'=>1,'u'=>0,'d'=>0]);User::withoutEvents(fn()=>$user->save());
  $nodes=[];foreach([1,2] as $n)$nodes[]=Server::create(['name'=>'Lease '.$n,'type'=>'vless','host'=>'127.0.0.1','port'=>24442+$n,'server_port'=>24442+$n,'rate'=>1,'group_ids'=>[(string)$group->id],'enabled'=>true]);
  return [$user,$nodes];
 }
 public function test_two_nodes_cannot_claim_different_ips_at_limit_one():void{
  [$user,$nodes]=$this->fixture();$s=app(DeviceLeaseService::class);$a=bin2hex(random_bytes(16));$b=bin2hex(random_bytes(16));
  try{
   $this->assertTrue($s->apply($nodes[0],'claim',$user->id,'9.9.9.9',$a));
   $this->assertFalse($s->apply($nodes[1],'claim',$user->id,'1.1.1.1',$b));
   $this->assertTrue($s->apply($nodes[1],'claim',$user->id,'9.9.9.9',$b));
   $this->assertTrue($s->apply($nodes[0],'release',$user->id,'9.9.9.9',$a));
   $this->assertFalse($s->apply($nodes[0],'claim',$user->id,'1.1.1.1',$a));
  }finally{$s->apply($nodes[0],'release',$user->id,'9.9.9.9',$a);$s->apply($nodes[1],'release',$user->id,'9.9.9.9',$b);}
  $this->assertTrue($s->apply($nodes[0],'claim',$user->id,'1.1.1.1',$a));$s->apply($nodes[0],'release',$user->id,'1.1.1.1',$a);
 }
 public function test_limit_reduction_keeps_oldest_ip_and_rejects_extra_ip_reclaims():void{
  [$user,$nodes]=$this->fixture();User::whereKey($user->id)->update(['device_limit'=>2]);$s=app(DeviceLeaseService::class);$a=bin2hex(random_bytes(16));$b=bin2hex(random_bytes(16));$c=bin2hex(random_bytes(16));
  $this->assertTrue($s->apply($nodes[0],'claim',$user->id,'9.9.9.9',$a));
  $this->assertTrue($s->apply($nodes[1],'claim',$user->id,'1.1.1.1',$b));
  User::whereKey($user->id)->update(['device_limit'=>1]);
  $this->assertFalse($s->apply($nodes[0],'claim',$user->id,'1.1.1.1',$c));
  $this->assertTrue($s->apply($nodes[0],'renew',$user->id,'9.9.9.9',$a));
  $this->assertFalse($s->apply($nodes[1],'renew',$user->id,'1.1.1.1',$b));
  $s->apply($nodes[0],'release',$user->id,'9.9.9.9',$a);
 }
 public function test_expired_lease_cannot_be_resurrected_by_late_renewal():void{
  [$user,$nodes]=$this->fixture();$s=app(DeviceLeaseService::class);$a=bin2hex(random_bytes(16));$b=bin2hex(random_bytes(16));
  $this->assertTrue($s->apply($nodes[0],'claim',$user->id,'192.0.2.1',$a));
  Redis::zadd('device_lease:{'.$user->id.'}:active',0,'192.0.2.1|'.$nodes[0]->id.'|'.$a);
  $this->assertFalse($s->apply($nodes[0],'renew',$user->id,'192.0.2.1',$a));
  $this->assertTrue($s->apply($nodes[1],'claim',$user->id,'192.0.2.2',$b));$s->apply($nodes[1],'release',$user->id,'192.0.2.2',$b);
 }
 public function test_renewal_checks_ban_expiry_quota_and_group_access():void{
  [$user,$nodes]=$this->fixture();$s=app(DeviceLeaseService::class);$a=bin2hex(random_bytes(16));
  $this->assertTrue($s->apply($nodes[0],'claim',$user->id,'192.0.2.1',$a));
  foreach([['banned'=>1],['expired_at'=>time()-1],['u'=>1073741824],['group_id'=>9999]] as $change){
   User::whereKey($user->id)->update($change);$this->assertFalse($s->apply($nodes[0],'renew',$user->id,'192.0.2.1',$a));
   User::whereKey($user->id)->update(['banned'=>0,'expired_at'=>time()+600,'u'=>0,'group_id'=>$user->group_id]);
  }
  $s->apply($nodes[0],'release',$user->id,'192.0.2.1',$a);
 }
 public function test_lease_api_and_batch_renewal_require_node_authentication():void{
  [$user,$nodes]=$this->fixture();$a=bin2hex(random_bytes(16));$token=bin2hex(random_bytes(16));admin_setting(['server_token'=>$token]);
  $body=['token'=>$token,'node_id'=>$nodes[0]->id,'user_id'=>$user->id,'ip'=>'192.0.2.1','lease_id'=>$a];
  $this->postJson('/api/v2/server/device/claim',$body)->assertOk()->assertJson(['allowed'=>true,'ttl_seconds'=>30]);
  $this->postJson('/api/v2/server/device/renew-batch',['token'=>$token,'node_id'=>$nodes[0]->id,'leases'=>[['user_id'=>$user->id,'ip'=>'192.0.2.1','lease_id'=>$a]]])->assertOk()->assertJson(['allowed'=>[$a=>true]]);
  $body['token']='wrong';$this->postJson('/api/v2/server/device/release',$body)->assertStatus(422);
  $body['token']=$token;$this->postJson('/api/v2/server/device/release',$body)->assertOk();
 }
 public function test_concurrent_process_claims_are_atomic():void{
  [$user,$nodes]=$this->fixture();$tokens=[bin2hex(random_bytes(16)),bin2hex(random_bytes(16))];$processes=[];
  foreach($nodes as $i=>$node){$code='require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();$s=$app->make(App\\Services\\DeviceLeaseService::class);exit($s->apply(App\\Models\\Server::findOrFail('.$node->id.'),"claim",'.$user->id.',"192.0.2.'.($i+1).'","'.$tokens[$i].'")?0:10);';$processes[]=new Process([PHP_BINARY,'-r',$code],base_path(),['APP_ENV'=>'testing','DB_CONNECTION'=>'mysql','DB_DATABASE'=>'xboardplus_integration'],null,15);}
  foreach($processes as $process)$process->start();$codes=[];foreach($processes as $process)$codes[]=$process->wait();sort($codes);$this->assertSame([0,10],$codes);
  foreach($nodes as $i=>$node)app(DeviceLeaseService::class)->apply($node,'release',$user->id,'192.0.2.'.($i+1),$tokens[$i]);
 }
 public function test_opaque_relay_and_legacy_snat_reject_limited_users():void{
  [$user,$nodes]=$this->fixture();$s=app(DeviceLeaseService::class);$a=bin2hex(random_bytes(16));
  $nodes[0]->forceFill(['protocol_settings'=>['device_identity'=>'opaque_relay']])->save();
  $this->assertFalse($s->apply($nodes[0],'claim',$user->id,'203.0.113.10',$a));
  $this->assertFalse($s->apply($nodes[1],'claim',$user->id,'0.0.0.0',$a));
 }
}
