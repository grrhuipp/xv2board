<?php

namespace App\Services;

use App\Models\User;
use App\Support\ApiResponse;
use App\Utils\CacheKey;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Cookie;

/** Horizon uses the existing admin login. A cookie never outlives that session. */
final class HorizonAdminAccess
{
    private const TTL = 6 * 3600;
    private const EXCHANGE_TTL = 60;

    public static function grant(Request $request)
    {
        $identity = self::identity($request);
        if (!self::sameOrigin($request) || !self::active($identity, $request)) {
            return ApiResponse::adminError('请使用本站管理员账号重新登录后打开队列监控', 403);
        }
        if ($request->boolean('cookie')) {
            return self::withGrant($request, $identity, ApiResponse::adminData([
                'redirect' => self::path(), 'expires_in' => self::TTL,
            ]));
        }

        // Older pages expect a redirect containing a token. Use a short-lived,
        // single-use code bound to this browser, never the actual grant token.
        $code = bin2hex(random_bytes(24));
        $nonce = bin2hex(random_bytes(24));
        $secure = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
        $exchangePath = '/' . trim($secure, '/') . '/horizon-auth';
        $key = self::exchangeKey($code, $nonce);
        if (!Cache::put($key, $identity, self::EXCHANGE_TTL)) {
            return ApiResponse::adminError('无法保存监控凭证，请检查缓存服务', 503);
        }
        return ApiResponse::adminData([
            'token' => $code, 'expires_in' => self::EXCHANGE_TTL, 'redirect' => $exchangePath . '?token=' . $code,
        ])->header('Cache-Control', 'no-store')->withCookie(new Cookie(
            'horizon_exchange', $nonce, time() + self::EXCHANGE_TTL, $exchangePath, null, $request->isSecure(), true, false, 'strict'
        ));
    }

    public static function exchange(Request $request)
    {
        $code = $request->query('token');
        $nonce = $request->cookie('horizon_exchange');
        if (!self::sameOrigin($request) || !is_string($code) || !is_string($nonce)) abort(403);
        $key = self::exchangeKey($code, $nonce);
        $identity = Cache::get($key);
        if (!self::active($identity, $request) || !Cache::add($key . ':used', 1, self::EXCHANGE_TTL)) {
            abort(403, '监控凭证已失效，请从后台重新打开');
        }
        Cache::forget($key);
        return self::withGrant($request, $identity, redirect(self::path())->header('Referrer-Policy', 'no-referrer'));
    }

    public static function authorized(Request $request): bool
    {
        if (!self::sameOrigin($request)) return false;
        // Keep admin SPA dashboard requests working without a Horizon cookie.
        if ($request->hasHeader('authorization') || $request->filled('auth_data')) {
            return self::active(self::identity($request), $request);
        }
        $token = $request->cookie('horizon_admin');
        if (!is_string($token) || $token === '') return false;
        if (!$request->isMethodSafe() && !$request->hasHeader('origin')) return false;
        return self::active(Cache::get('horizon:grant:' . hash('sha256', $token)), $request);
    }

    private static function path(): string
    {
        return '/' . trim(config('horizon.path', 'monitor'), '/');
    }

    private static function exchangeKey(string $code, string $nonce): string
    {
        return 'horizon:exchange:' . hash('sha256', $code . ':' . $nonce);
    }

    private static function withGrant(Request $request, array $identity, $response)
    {
        $token = bin2hex(random_bytes(32));
        if (!Cache::put('horizon:grant:' . hash('sha256', $token), $identity, self::TTL)) {
            return ApiResponse::adminError('无法保存监控凭证，请检查缓存服务', 503);
        }
        return $response->header('Cache-Control', 'no-store')->withCookie(new Cookie(
            'horizon_admin', $token, time() + self::TTL, self::path(), null, $request->isSecure(), true, false, 'strict'
        ));
    }

    private static function identity(Request $request): ?array
    {
        $jwt = $request->input('auth_data') ?? $request->header('authorization');
        if (!is_string($jwt) || $jwt === '') return null;
        try {
            $claims = JWT::decode($jwt, new Key(config('app.key'), 'HS256'));
            if (empty($claims->id) || empty($claims->session)) return null;
            return [
                'id' => $claims->id, 'session' => $claims->session,
                'origin' => $request->getSchemeAndHttpHost(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function active(?array $identity, Request $request): bool
    {
        if (!$identity || $identity['origin'] !== $request->getSchemeAndHttpHost()) return false;
        $sessions = Cache::get(CacheKey::get('USER_SESSIONS', $identity['id']), []);
        // AuthService caches JWT claims. Recheck session and live role on every request.
        return isset($sessions[$identity['session']]) && User::whereKey($identity['id'])
            ->where('is_admin', 1)->where('banned', 0)->exists();
    }

    private static function sameOrigin(Request $request): bool
    {
        $origin = $request->getSchemeAndHttpHost();
        $site = $request->header('sec-fetch-site');
        if ($site && !in_array($site, ['same-origin', 'none'], true)) return false;
        if ($request->hasHeader('origin') && $request->header('origin') !== $origin) return false;
        $referer = $request->header('referer');
        if ($referer && $referer !== $origin && !str_starts_with($referer, $origin . '/')) return false;
        $hosts = config('v2board.whitehost');
        return !$hosts || in_array(strtolower($request->getHttpHost()), array_map('trim', explode(',', strtolower($hosts))), true);
    }
}
