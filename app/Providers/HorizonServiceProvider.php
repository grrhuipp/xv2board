<?php

namespace App\Providers;

use App\Services\HorizonAdminAccess;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;
use Laravel\Horizon\Http\Middleware\Authenticate;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function register()
    {
        parent::register();
        // The package builds its route stack before this provider's boot().
        // Replace only the JWT-only admin guard; keep any brand restrictions.
        $middleware = array_diff((array)config('horizon.middleware', []), [
            'admin', \App\Http\Middleware\Admin::class,
        ]);
        $middleware[] = Authenticate::class;
        config(['horizon.middleware' => array_values(array_unique($middleware))]);
    }

    protected function authorization()
    {
        // No local-environment bypass, including on the monitoring API.
        Horizon::auth(fn ($request) => HorizonAdminAccess::authorized($request));
    }
}
