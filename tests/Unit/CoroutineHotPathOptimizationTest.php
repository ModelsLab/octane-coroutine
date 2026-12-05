<?php

namespace Tests\Unit;

use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Cookie\CookieJar;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as BaseHttpKernel;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Routing\Router;
use Illuminate\Session\SessionManager;
use Laravel\Octane\Listeners\CreateConfigurationSandbox;
use Laravel\Octane\Listeners\CreateUrlGeneratorSandbox;
use Laravel\Octane\Listeners\FlushArrayCache;
use Laravel\Octane\Listeners\FlushAuthenticationState;
use Laravel\Octane\Listeners\FlushLogContext;
use Laravel\Octane\Listeners\FlushMonologState;
use Laravel\Octane\Listeners\FlushQueuedCookies;
use Laravel\Octane\Listeners\FlushSessionState;
use Laravel\Octane\Listeners\FlushTranslatorCache;
use Laravel\Octane\Listeners\FlushVite;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Coroutine\CoroutineApplication;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use PHPUnit\Framework\TestCase;

class CoroutineHotPathOptimizationTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::clear();
        parent::tearDown();
    }

    public function test_bound_non_class_services_do_not_trigger_autoloader_in_coroutine_make(): void
    {
        $base = new Application(__DIR__);
        $base->instance('events', new Dispatcher($base));
        $base->instance('db', new \stdClass());
        $base->instance('files', new \stdClass());
        $base->instance('hash', new \stdClass());
        $base->instance('encrypter', new \stdClass());

        $proxy = new CoroutineApplication($base);
        $scope = new RequestScope($base, Request::create('/hot-path', 'GET'));
        Context::set('octane.request_scope', $scope);

        // Warm one pass so any one-time negative cache initializes cleanly
        foreach (['events', 'db', 'files', 'hash', 'encrypter'] as $key) {
            $proxy->make($key);
        }

        $autoloadCalls = [];
        $spy = static function (string $class) use (&$autoloadCalls): void {
            $autoloadCalls[] = $class;
        };

        spl_autoload_register($spy);

        try {
            for ($i = 0; $i < 20; $i++) {
                $proxy->make('events');
                $proxy->make('db');
                $proxy->make('files');
                $proxy->make('hash');
                $proxy->make('encrypter');
            }
        } finally {
            spl_autoload_unregister($spy);
        }

        $this->assertSame([], $autoloadCalls, 'Bound non-class container keys must not invoke the PHP autoloader.');
    }

    public function test_sentry_autoloader_is_not_probed_when_sentry_is_not_bound(): void
    {
        $base = new Application(__DIR__);

        $sentryProbes = [];
        $spy = static function (string $class) use (&$sentryProbes): void {
            if (str_starts_with($class, 'Sentry\\')) {
                $sentryProbes[] = $class;
            }
        };

        spl_autoload_register($spy);

        try {
            new RequestScope($base, Request::create('/no-sentry', 'GET'));
        } finally {
            spl_autoload_unregister($spy);
        }

        $this->assertSame([], $sentryProbes, 'RequestScope must not autoload Sentry classes when Sentry is not bound.');
    }

    public function test_custom_http_kernel_subclass_is_still_scoped_and_aliased(): void
    {
        $base = new Application(__DIR__);
        $events = new Dispatcher($base);
        $router = new Router($events, $base);
        $kernel = new CustomHotPathHttpKernel($base, $router);

        $base->instance('events', $events);
        $base->instance('router', $router);
        $base->instance(\Illuminate\Contracts\Http\Kernel::class, $kernel);
        $base->instance(CustomHotPathHttpKernel::class, $kernel);

        $proxy = new CoroutineApplication($base);
        $scope = new RequestScope($base, Request::create('/custom-kernel', 'GET'));
        Context::set('octane.request_scope', $scope);

        $scoped = $proxy->make(CustomHotPathHttpKernel::class);

        $this->assertInstanceOf(CustomHotPathHttpKernel::class, $scoped);
        $this->assertNotSame($kernel, $scoped);
        $this->assertSame($scoped, $proxy->make(\Illuminate\Contracts\Http\Kernel::class));
        $this->assertSame($scoped, $proxy->make(BaseHttpKernel::class));
    }

    public function test_coroutine_request_received_listeners_do_not_eagerly_clone_unused_services(): void
    {
        $base = new Application(__DIR__);
        $base->instance('config', new ConfigRepository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]],
            'session' => ['driver' => 'array', 'lifetime' => 120, 'cookie' => 'test_session'],
        ]));
        $base->instance('cookie', new CookieJar());
        $base->instance('log', new LogManager($base));
        $base->instance('session', new SessionManager($base));
        $base->instance('cache', new CacheManager($base));
        $base->instance(Vite::class, new Vite());

        $proxy = new CoroutineApplication($base);
        $scope = new RequestScope($base, Request::create('/lazy', 'GET'));
        Context::set('octane.request_scope', $scope);

        $event = (object) ['app' => $base, 'sandbox' => $proxy];

        (new CreateConfigurationSandbox)->handle($event);
        (new CreateUrlGeneratorSandbox)->handle($event);
        (new FlushLogContext)->handle($event);
        (new FlushMonologState)->handle($event);
        (new FlushSessionState)->handle($event);
        (new FlushAuthenticationState)->handle($event);
        (new FlushQueuedCookies)->handle($event);
        (new FlushArrayCache)->handle($event);
        (new FlushTranslatorCache)->handle($event);
        (new FlushVite)->handle($event);

        $this->assertSame(['request'], array_keys($scope->all()), 'Unused scoped services must not be eagerly cloned during RequestReceived.');

        // If a service WAS resolved in the current scope, the listener must still flush it.
        $cookie = $proxy->make('cookie');
        $cookie->queue('token', 'abc');
        $this->assertNotEmpty($cookie->getQueuedCookies());

        (new FlushQueuedCookies)->handle($event);
        $this->assertSame([], $cookie->getQueuedCookies(), 'Already-resolved scoped services must still be flushed by listeners.');
    }
}

class CustomHotPathHttpKernel extends BaseHttpKernel
{
}
