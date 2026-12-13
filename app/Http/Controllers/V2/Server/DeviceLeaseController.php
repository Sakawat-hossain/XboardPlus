<?php
namespace App\Http\Controllers\V2\Server;
use App\Http\Controllers\Controller;
use App\Services\DeviceLeaseService;
use Illuminate\Http\Request;

class DeviceLeaseController extends Controller
{
    public function apply(Request $request, string $operation)
    {
        $data=$request->validate(['user_id'=>'required|integer|min:1','ip'=>'required|ip','lease_id'=>'required|string|regex:/\A[a-f0-9]{32}\z/']);
        $allowed=app(DeviceLeaseService::class)->apply($request->attributes->get('node_info'),$operation,(int)$data['user_id'],$data['ip'],$data['lease_id']);
        return response()->json(['allowed'=>$allowed,'ttl_seconds'=>DeviceLeaseService::TTL]);
    }

    public function renewBatch(Request $request)
    {
        $data=$request->validate(['leases'=>'required|array|max:128','leases.*.user_id'=>'required|integer|min:1','leases.*.ip'=>'required|ip','leases.*.lease_id'=>'required|string|distinct|regex:/\A[a-f0-9]{32}\z/']);
        $users=\App\Models\User::whereIn('id',array_column($data['leases'],'user_id'))->get()->keyBy('id');
        $service=app(DeviceLeaseService::class);$node=$request->attributes->get('node_info');$allowed=[];
        foreach($data['leases'] as $lease){$user=$users->get($lease['user_id']);$allowed[$lease['lease_id']]=$user && $service->apply($node,'renew',(int)$lease['user_id'],$lease['ip'],$lease['lease_id'],$user);}
        return response()->json(['allowed'=>(object)$allowed,'ttl_seconds'=>DeviceLeaseService::TTL]);
    }
}
