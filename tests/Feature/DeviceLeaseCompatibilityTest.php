<?php
namespace Tests\Feature;
use App\Models\{User,Plan,Server,ServerGroup};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class DeviceLeaseCompatibilityTest extends TestCase
{
 use RefreshDatabase;
 public function test_legacy_agents_cannot_fetch_limited_identities():void{
  $group=new ServerGroup;$group->name='Device policy';$group->save();
  $plan=Plan::create(['name'=>'Device policy','transfer_enable'=>1,'group_id'=>$group->id,'reset_traffic_method'=>2]);
  $user=User::create(['email'=>'device-policy@example.test','password'=>bcrypt('test-password'),'uuid'=>(string)\Illuminate\Support\Str::uuid(),'token'=>bin2hex(random_bytes(16)),'plan_id'=>$plan->id,'group_id'=>$group->id,'transfer_enable'=>1073741824,'expired_at'=>time()+600,'device_limit'=>1]);
  $node=Server::create(['name'=>'Policy test','type'=>'vless','host'=>'127.0.0.1','port'=>24443,'server_port'=>24443,'group_ids'=>[(string)$group->id],'enabled'=>true,'rate'=>1]);
  admin_setting(['server_token'=>'compatibility-token']);
  $url='/api/v2/server/user?node_id='.$node->id.'&token=compatibility-token';
  $this->getJson($url)->assertOk()->assertJsonCount(0,'users');
  $this->withHeader('X-XboardPlus-Device-Leases','1')->getJson($url)->assertOk()->assertJsonCount(1,'users');
 }
}
