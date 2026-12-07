<?php

use App\Services\ThemeService;
use Illuminate\Http\Request;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function (Request $request) {
    if (config('v2board.app_url') && config('v2board.safe_mode_enable', 0)) {
        if ($request->server('HTTP_HOST') !== parse_url(config('v2board.app_url'))['host']) {
            abort(403);
        }
    }
    $renderParams = [
        'title' => config('v2board.app_name', 'V2Board'),
        'theme' => config('v2board.frontend_theme', 'default'),
        'version' => config('app.version'),
        'description' => config('v2board.app_description', 'V2Board is best'),
        'logo' => config('v2board.logo')
    ];

    if (!config("theme.{$renderParams['theme']}")) {
        $themeService = new ThemeService($renderParams['theme']);
        $themeService->init();
    }

    $renderParams['theme_config'] = config('theme.' . config('v2board.frontend_theme', 'default'));
    return view('theme::' . config('v2board.frontend_theme', 'default') . '.dashboard', $renderParams);
});

//TODO:: 兼容
Route::get('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))), function () {
    return view('admin', [
        'title' => config('v2board.app_name', 'V2Board'),
        'theme_sidebar' => config('v2board.frontend_theme_sidebar', 'light'),
        'theme_header' => config('v2board.frontend_theme_header', 'dark'),
        'theme_color' => config('v2board.frontend_theme_color', 'default'),
        'background_url' => config('v2board.frontend_background_url'),
        'version' => config('app.version'),
        'logo' => config('v2board.logo'),
        'secure_path' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))))
    ]);
});

if (!empty(config('v2board.subscribe_path'))) {
    Route::get(config('v2board.subscribe_path'), 'V1\\Client\\ClientController@subscribe')->middleware('client');
}
// Subscription analysis shell; all data APIs require administrator authentication.
Route::get('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))) . '/subscription-analysis', function (Request $request) {
    $host = $request->header('x-forwarded-host', $request->server('HTTP_HOST'));
    if ($wh = config('v2board.whitehost')) {
        if (!in_array(strtolower($host), array_map('strtolower', explode(',', $wh)))) abort(403);
    }
    return redirect('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))) . '#/subscription/analysis');
});

// A separate shell for opted-in pilot sites. All policy data is fetched through administrator APIs.
Route::get('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))) . '/device-trust-policy',
    'V1\\Admin\\DeviceTrustPolicyController@page')->middleware(\App\Http\Middleware\DeviceTrustPilotEnabled::class);

// SmartRoute 管理页面
Route::get('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))) . '/smart-route', function (Request $request) {
    $host = $request->header('x-forwarded-host', $request->server('HTTP_HOST'));
    if ($wh = config('v2board.whitehost')) {
        $whitelist = array_map('strtolower', explode(',', $wh));
        if (!in_array(strtolower($host), $whitelist)) {
            abort(403);
        }
    }
    return view('admin.smart-route', [
        'title' => config('v2board.app_name', 'V2Board'),
        'logo' => config('v2board.logo'),
        'secure_path' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))))
    ]);
});

// 用户画像统计页面（APP 版本 / 设备品牌 / 真实IP归属地 / 运营商 / 系统分布）
Route::get('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))) . '/app-audience', function (Request $request) {
    $host = $request->header('x-forwarded-host', $request->server('HTTP_HOST'));
    if ($wh = config('v2board.whitehost')) {
        $whitelist = array_map('strtolower', explode(',', $wh));
        if (!in_array(strtolower($host), $whitelist)) {
            abort(403);
        }
    }
    return view('admin.app-audience', [
        'title' => config('v2board.app_name', 'V2Board'),
        'logo' => config('v2board.logo'),
        'secure_path' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))))
    ]);
});

// 旧管理页使用一次性跳转码。新版在管理员 API 中直接签发监控 Cookie。
Route::get('/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))) . '/horizon-auth', function (Request $request) {
    return \App\Services\HorizonAdminAccess::exchange($request);
});
