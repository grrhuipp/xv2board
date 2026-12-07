<?php

namespace App\Http\Routes\V1;

use App\Http\Middleware\DeviceTrustPilotEnabled;
use App\Services\AppClient\AppClientSettings;
use Illuminate\Contracts\Routing\Registrar;

class DeviceTrustHardwareRoute
{
    public function map(Registrar $router)
    {
        $router->group(['prefix' => AppClientSettings::path() . '/device-trust/hardware',
            'middleware' => [DeviceTrustPilotEnabled::class, 'smart_route_auth']], function ($router) {
            $router->post('challenge', 'V1\DeviceTrust\DeviceTrustHardwareController@challenge');
            $router->post('bind', 'V1\DeviceTrust\DeviceTrustHardwareController@bind');
        });
    }
}
