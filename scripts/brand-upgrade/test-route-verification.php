<?php

declare(strict_types=1);

// Minimal Laravel provider-contract fixture. No vendor, application, DB or Redis.
namespace Illuminate\Support\Facades {
    class Facade
    {
        public static $application;
        public static function setFacadeApplication($app): void { self::$application = $app; }
    }
    class Route extends Facade {}
}

namespace App\Providers {
    class RouteServiceProvider
    {
        private $app;
        // Match Laravel 8 ServiceProvider's untyped mandatory constructor.
        public function __construct($app) { $this->app = $app; }
        public function map(): void { $this->app['router']->mapped = true; }
        public function boot(): void { throw new \RuntimeException('Application provider boot must not run.'); }
    }
}

namespace {
    final class RouteVerificationApplication implements \ArrayAccess
    {
        public object $router;
        public function __construct()
        {
            $this->router = new class {
                public bool $mapped = false;
                public string $prefix = 'app';
                public function getRoutes(): array
                {
                    if (!$this->mapped) throw new \RuntimeException('Provider map was not called.');
                    $routes = [];
                    foreach ([
                        ['POST', 'api/v1/' . $this->prefix . '/login'],
                        ['GET', 'api/v1/' . $this->prefix . '/subscribe'],
                        ['POST', 'api/v1/' . $this->prefix . '/device/self-service/verify'],
                        ['POST', 'api/v1/' . $this->prefix . '/smart-route/device/register'],
                        ['POST', 'api/v1/' . $this->prefix . '/smart-route/manifest/resolve'],
                        ['POST', 'api/v1/' . $this->prefix . '/smart-route/provider/fetch'],
                    ] as [$method, $uri]) {
                        $routes[] = new class($method, $uri) {
                            private string $method;
                            private string $path;
                            public function __construct(string $method, string $path) { $this->method = $method; $this->path = $path; }
                            public function methods(): array { return [$this->method]; }
                            public function uri(): string { return $this->path; }
                        };
                    }
                    return $routes;
                }
            };
        }
        public function make(string $abstract)
        {
            throw new \RuntimeException('Minimal bootstrap cannot auto-resolve an untyped provider $app constructor.');
        }
        public function offsetGet($key): mixed
        {
            if ($key !== 'router') throw new \RuntimeException('Unexpected container access.');
            return $this->router;
        }
        public function offsetExists($key): bool { return $key === 'router'; }
        public function offsetSet($key, $value): void { throw new \RuntimeException('Unexpected container mutation.'); }
        public function offsetUnset($key): void { throw new \RuntimeException('Unexpected container mutation.'); }
    }

    function runRouteVerificationFixture(): bool
    {
        $app = new RouteVerificationApplication();
        foreach (['app', 'jiuxiang', 'brand-v2_1'] as $prefix) {
            $app->router->prefix = $prefix;
            \JiuxiangUpgrade\verifyRoutes($app, $prefix);
        }
        try {
            \JiuxiangUpgrade\verifyRoutes($app, 'another');
            return false;
        } catch (\JiuxiangUpgrade\UpgradeFailure $expected) {}
        return $app->router->mapped && \Illuminate\Support\Facades\Facade::$application === $app;
    }

    if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
        require __DIR__ . '/upgrade-helper.php';
        if (!runRouteVerificationFixture()) throw new \RuntimeException('Route verification failed.');
        echo "PASS: minimal route-provider construction; no application provider boot or service access.\n";
    }
}
