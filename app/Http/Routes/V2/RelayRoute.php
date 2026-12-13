<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\RelayController;
use Illuminate\Contracts\Routing\Registrar;

class RelayRoute
{
    public function map(Registrar $router)
    {
        $router->post('relay/heartbeat', [RelayController::class, 'heartbeat'])->middleware('throttle:300,1');
        $router->group(['prefix' => admin_setting('secure_path', 'admin').'/relay', 'middleware' => ['admin', 'log']], function ($router) {
            $router->get('agents', [RelayController::class, 'agents']);
            $router->post('save', [RelayController::class, 'save']);
        });
    }
}
