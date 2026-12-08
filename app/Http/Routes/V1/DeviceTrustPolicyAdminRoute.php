<?php

namespace App\Http\Routes\V1;

use App\Http\Middleware\DeviceTrustPilotEnabled;
use Illuminate\Contracts\Routing\Registrar;

class DeviceTrustPolicyAdminRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => [DeviceTrustPilotEnabled::class, 'admin', 'log'],
        ], function ($router) {
            $router->get('device-trust/policy', 'V1\Admin\DeviceTrustPolicyController@fetch');
            $router->post('device-trust/policy', 'V1\Admin\DeviceTrustPolicyController@save');
            $router->post('device-trust/policy/group-precedence', 'V1\Admin\DeviceTrustPolicyController@groupPrecedence');
            $router->get('device-trust/registration-settings', 'V1\Admin\DeviceTrustPolicyController@registrationSettings');
            $router->post('device-trust/registration-settings', 'V1\Admin\DeviceTrustPolicyController@saveRegistrationSettings');
            $router->get('device-trust/source-settings', 'V1\Admin\DeviceTrustPolicyController@sourceSettings');
            $router->post('device-trust/source-settings', 'V1\Admin\DeviceTrustPolicyController@saveSourceSettings');
            $router->get('device-trust/install/{install}/rating', 'V1\Admin\DeviceTrustPolicyController@rating')
                ->where('install', '(?:DVE_)?[0-9a-f]{64}');
            $router->post('device-trust/install/{install}/rating/preview', 'V1\Admin\DeviceTrustPolicyController@preview')
                ->where('install', '(?:DVE_)?[0-9a-f]{64}')->withoutMiddleware('log');
            $router->post('device-trust/install/restriction', 'V1\Admin\DeviceTrustPolicyController@restriction');
        });
    }
}
