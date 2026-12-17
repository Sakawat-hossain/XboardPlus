<?php
require dirname(__DIR__) . '/vendor/autoload.php';
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Database\Capsule\Manager as Capsule;
use App\Models\User;
use App\Models\Order;
use App\Models\Plan;
use App\Services\OrderService;
use App\Services\TrafficResetService;
use Carbon\Carbon;
$c = new Container;
Container::setInstance($c);
Facade::setFacadeApplication($c);
$c->instance('app', $c);
$c->instance('config', new Illuminate\Config\Repository(['app'=>['timezone'=>'UTC']]));
$db = new Capsule($c);
$db->addConnection(['driver'=>'sqlite','database'=>':memory:','prefix'=>'']);
$db->setAsGlobal(); $db->bootEloquent();
$c->instance('db',$db->getDatabaseManager());
Capsule::schema()->create('v2_user', function($t){$t->increments('id');$t->integer('balance')->default(0);$t->timestamps();});
Capsule::schema()->create('v2_order', function($t){$t->increments('id');$t->integer('user_id');$t->integer('status');$t->integer('balance_amount');$t->timestamps();});
Capsule::schema()->create('personal_access_tokens', function($t){$t->increments('id');$t->string('token');$t->string('tokenable_type');$t->integer('tokenable_id');$t->timestamp('expires_at');$t->timestamps();});
$results=[];
$u=User::create(['balance'=>0]);
$o=Order::create(['user_id'=>$u->id,'status'=>0,'balance_amount'=>1000]);
$a=Order::find($o->id); $b=Order::find($o->id);
(new OrderService($a))->cancel(); (new OrderService($b))->cancel();
$results['stale_cancellations']=['expected_balance'=>1000,'actual_balance'=>User::find($u->id)->balance];
Laravel\Sanctum\PersonalAccessToken::forceCreate(['token'=>hash('sha256','synthetic-token'),'tokenable_type'=>User::class,'tokenable_id'=>$u->id,'expires_at'=>'2020-01-01 00:00:00']);
$results['expired_token']=['expected'=>'rejected','actual'=>App\Services\AuthService::findUserByBearerToken('Bearer synthetic-token')?->id];
$svc=new TrafficResetService;
$r=new ReflectionMethod($svc,'getNextMonthFirstDay');
$results['first_of_month']=['input'=>'2026-01-31','expected'=>'2026-02-01','actual'=>$r->invoke($svc,Carbon::parse('2026-01-31'))->toDateString()];
$u2=(new User)->forceFill(['expired_at'=>Carbon::parse('2026-05-31')->timestamp]);
$r=new ReflectionMethod($svc,'getNextMonthlyReset');
$results['monthly_reset']=['input'=>'2026-02-01, expiry day 31','expected'=>'2026-02-28','actual'=>$r->invoke($svc,$u2,Carbon::parse('2026-02-01'))->toDateString()];
$o2=(new Order)->forceFill(['total_amount'=>10000,'discount_amount'=>10000]);
(new OrderService($o2))->setVipDiscount((new User)->forceFill(['discount'=>20]));
$results['stacked_discount']=['expected_minimum'=>0,'actual_total'=>$o2->total_amount];
$p=new Plan(['id'=>1,'show'=>true,'sell'=>false,'renew'=>true,'capacity_limit'=>null,'prices'=>['monthly'=>10]]);
try {(new App\Services\PlanService($p))->validatePurchase((new User)->forceFill(['plan_id'=>2]),'monthly');$v='accepted';} catch(Throwable $e){$v=$e->getMessage();}
$results['disabled_sales']=['expected'=>'rejected','actual'=>$v];
try {(new App\Services\PlanService($p))->getAvailablePeriods($p);$v='no exception';} catch(Throwable $e){$v=get_class($e).': '.$e->getMessage();}
$results['available_periods']=$v;


$c->instance('db.schema',Capsule::schema());
$migration=require dirname(__DIR__) . '/database/migrations/2025_07_01_122908_create_gift_card_tables.php';
$migration->up();
$template=App\Models\GiftCardTemplate::create(['name'=>'Synthetic','type'=>1,'status'=>1,'rewards'=>['balance'=>1000],'admin_id'=>1]);
App\Models\GiftCardCode::create(['template_id'=>$template->id,'code'=>'GCSYNTHETIC1','max_usage'=>1]);
$u3=User::create(['balance'=>0]);
$g1=(new App\Services\GiftCardService('GCSYNTHETIC1'))->setUser(User::find($u3->id))->validate();
$g2=(new App\Services\GiftCardService('GCSYNTHETIC1'))->setUser(User::find($u3->id))->validate();
$g1->redeem(); try { $g2->redeem(); } catch (\App\Exceptions\ApiException $e) {}
$results['gift_card_stale_redemptions']=['expected_balance'=>1000,'actual_balance'=>User::find($u3->id)->balance,'actual_usage_records'=>App\Models\GiftCardUsage::count(),'recorded_usage_count'=>App\Models\GiftCardCode::first()->usage_count];
require dirname(__DIR__) . '/plugins-core/Epay/Plugin.php';
$epay=new Plugin\Epay\Plugin('epay'); $epay->setConfig(['key'=>'synthetic-key']);
$payload=['out_trade_no'=>'synthetic-order','trade_no'=>'synthetic-gateway','money'=>'0.01','trade_status'=>'WAIT_BUYER_PAY'];
ksort($payload); $payload['sign']=md5(stripslashes(urldecode(http_build_query($payload))).'synthetic-key'); $payload['sign_type']='MD5';
$epayResult = $epay->notify($payload);
$results['epay_unpaid_notification']=['expected'=>'ignored','actual'=>is_array($epayResult) ? (($epayResult['ignored'] ?? false) === true) : ($epayResult === false)];
$festival=new App\Models\GiftCardTemplate(['type'=>2,'rewards'=>['plan_id'=>3,'plan_validity_days'=>30,'invite_reward_rate'=>0.2],'special_config'=>['festival_bonus'=>2,'start_time'=>time()-60,'end_time'=>time()+60]]);
$results['festival_plan_id']=$festival->calculateActualRewards(new User);

$c->instance(App\Support\Setting::class,new class { public function get($key){return null;} });
Capsule::schema()->table('v2_user',function($t){$t->integer('expired_at')->nullable();$t->integer('plan_id')->nullable();$t->integer('group_id')->nullable();$t->integer('transfer_enable')->nullable();$t->integer('speed_limit')->nullable();$t->integer('device_limit')->nullable();});
Capsule::schema()->table('v2_order',function($t){$t->integer('plan_id')->nullable();$t->integer('type')->nullable();$t->string('period')->nullable();$t->integer('term_start_at')->nullable();$t->integer('term_end_at')->nullable();$t->integer('term_net_amount')->nullable();});
Capsule::schema()->create('v2_plan',function($t){$t->increments('id');$t->integer('group_id')->nullable();$t->integer('transfer_enable');$t->integer('speed_limit')->nullable();$t->integer('device_limit')->nullable();$t->timestamps();});
$plan=Plan::create(['group_id'=>1,'transfer_enable'=>10]);
$user=User::forceCreate(['balance'=>0,'plan_id'=>$plan->id,'expired_at'=>Carbon::parse('2027-01-15')->timestamp]);
$order=Order::forceCreate(['user_id'=>$user->id,'plan_id'=>$plan->id,'type'=>2,'status'=>1,'balance_amount'=>0,'period'=>'monthly']);
$oa=Order::find($order->id); $ob=Order::find($order->id);
(new OrderService($oa))->open(); (new OrderService($ob))->open();
$results['stale_order_open']=['expected'=>'2027-02-15','actual'=>Carbon::createFromTimestamp(User::find($user->id)->expired_at)->toDateString()];



$c->instance('cache',new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore));
$c->instance('translator',new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader,'en'));
Capsule::schema()->table('v2_user',function($t){$t->string('email')->nullable();$t->string('password')->nullable();$t->string('password_algo')->nullable();$t->string('password_salt')->nullable();$t->integer('banned')->default(0);});
$authUser=User::forceCreate(['balance'=>0,'email'=>'ratetest@example.com','password'=>password_hash('old-password',PASSWORD_DEFAULT)]);
$login=new App\Services\Auth\LoginService;
for($i=0;$i<5;$i++){$login->login('ratetest@example.com','wrong-password');}
$blocked=$login->login('ratetest@example.com','wrong-password');
$bypass=$login->login('RateTest@example.com','wrong-password');
$results['login_case_limit']=['lowercase_status'=>$blocked[1][0],'mixed_case_status'=>$bypass[1][0]];
Laravel\Sanctum\PersonalAccessToken::forceCreate(['token'=>hash('sha256','synthetic-reset-token'),'tokenable_type'=>User::class,'tokenable_id'=>$authUser->id,'expires_at'=>'2030-01-01']);
Illuminate\Support\Facades\Cache::put(App\Utils\CacheKey::get('EMAIL_VERIFY_CODE',$authUser->email),'123456',300);
$reset=$login->resetPassword($authUser->email,'123456','new-password');
$results['password_reset_sessions']=['reset_success'=>$reset[0],'remaining_tokens'=>$authUser->tokens()->count()];


$assertions = [
'cancel once' => $results['stale_cancellations']['actual_balance'] == 1000,
'expired token rejected' => $results['expired_token']['actual'] === null,
'first of month' => $results['first_of_month']['actual'] === '2026-02-01',
'anniversary' => $results['monthly_reset']['actual'] === '2026-02-28',
'discount capped' => $results['stacked_discount']['actual_total'] === 0,
'sales disabled' => $results['disabled_sales']['actual'] !== 'accepted',
'gift once' => $results['gift_card_stale_redemptions']['actual_balance'] == 1000,
'unpaid rejected' => $results['epay_unpaid_notification']['actual'] === true,
'plan unchanged' => $results['festival_plan_id']['plan_id'] === 3,
'fulfill once' => $results['stale_order_open']['actual'] === '2027-02-15',
'case limit' => $results['login_case_limit']['mixed_case_status'] === 429,
'reset revokes sessions' => $results['password_reset_sessions']['remaining_tokens'] === 0,
];
echo json_encode($assertions, JSON_PRETTY_PRINT), PHP_EOL;
exit(in_array(false, $assertions, true) ? 1 : 0);
