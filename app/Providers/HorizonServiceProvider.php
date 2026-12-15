<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * Authorize both session/request users and Sanctum bearer admins so /monitor/*
     * and /api/v2/admin/system/getQueueMasters work consistently.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(function (Request $request) {
            $user = $request->user() ?? Auth::guard('sanctum')->user();
            return Gate::forUser($user)->allows('viewHorizon', [$user]);
        });
    }

    protected function gate(): void
    {
        Gate::define('viewHorizon', function ($user = null) {
            return $user !== null
                && (bool) $user->is_admin
                && !(bool) $user->banned;
        });
    }
}
