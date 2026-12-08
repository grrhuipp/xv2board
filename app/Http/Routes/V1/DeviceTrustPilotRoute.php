<?php

namespace App\Http\Routes\V1;

use App\Http\Middleware\DeviceTrustPilotEnabled;
use App\Services\AppClient\AppClientSettings;
use Illuminate\Contracts\Routing\Registrar;

final class DeviceTrustPilotRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => AppClientSettings::path() . '/device-trust',
            'middleware' => [DeviceTrustPilotEnabled::class, 'smart_route_auth'],
        ], function ($router) {
            $router->post('admission', 'V1\DeviceTrust\DeviceTrustAppController@admission');
            $router->post('challenge', 'V1\DeviceTrust\DeviceTrustAppController@challenge');
            $router->post('config', 'V1\DeviceTrust\DeviceTrustAppController@config');
        });

        $router->group([
            'prefix' => 'device-trust/node',
            'middleware' => [DeviceTrustPilotEnabled::class],
        ], function ($router) {
            $router->post('sync', 'V1\DeviceTrust\DeviceTrustNodeController@sync');
            $router->post('ack', 'V1\DeviceTrust\DeviceTrustNodeController@ack');
            $router->post('usage', 'V1\DeviceTrust\DeviceTrustUsageController@store');
            $router->post('source-activity', 'V1\DeviceTrust\DeviceSourceActivityController@store');
        });
    }
}
