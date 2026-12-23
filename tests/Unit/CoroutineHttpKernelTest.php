<?php

namespace Tests\Unit;

use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Laravel\Octane\Swoole\Coroutine\HttpKernel;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Tests\TestCase;

class CoroutineHttpKernelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        KernelProbe::$log = [];
        $this->app['router']->get('/kernel-probe', fn () => 'ok')
            ->middleware([PlainProbeMiddleware::class, TerminableProbeMiddleware::class.':x', 'probe.bound']);
        $this->app->bind('probe.bound', TerminableProbeMiddleware::class);
    }

    public function test_only_middleware_that_can_terminate_is_built_again(): void
    {
        $this->assertSame([
            'build plain', 'build terminable', 'build terminable',
            'build terminable', 'terminate', 'build terminable', 'terminate',
        ], $this->logFor(HttpKernel::fromKernel($this->stockKernel())));
    }

    public function test_the_stock_kernel_terminates_the_same_middleware(): void
    {
        $terminated = fn (array $log) => array_values(array_filter($log, fn ($line) => $line === 'terminate'));

        $this->assertSame(
            $terminated($this->logFor(clone $this->stockKernel())),
            $terminated($this->logFor(HttpKernel::fromKernel($this->stockKernel()))),
        );
    }

    public function test_an_applications_own_kernel_is_kept(): void
    {
        $custom = new class($this->app, $this->app['router']) extends Kernel {};
        $this->app->instance(HttpKernelContract::class, $custom);

        $resolved = (new RequestScope($this->app, Request::create('/')))->resolve(HttpKernelContract::class, $this->app);

        $this->assertInstanceOf($custom::class, $resolved);
        $this->assertNotSame($custom, $resolved);
    }

    public function test_the_stock_kernel_is_replaced_per_request_with_its_configuration(): void
    {
        $stock = $this->stockKernel();
        $stock->pushMiddleware(PlainProbeMiddleware::class);
        $this->app->instance(HttpKernelContract::class, $stock);

        $resolved = (new RequestScope($this->app, Request::create('/')))->resolve(HttpKernelContract::class, $this->app);

        $this->assertInstanceOf(HttpKernel::class, $resolved);
        $this->assertSame($stock->getGlobalMiddleware(), $resolved->getGlobalMiddleware());
        $this->assertSame($stock->getMiddlewareGroups(), $resolved->getMiddlewareGroups());
    }

    private function stockKernel(): Kernel
    {
        return new Kernel($this->app, $this->app['router']);
    }

    private function logFor(Kernel $kernel): array
    {
        KernelProbe::$log = [];
        $request = Request::create('/kernel-probe');
        $kernel->terminate($request, $kernel->handle($request));

        return KernelProbe::$log;
    }
}

class KernelProbe
{
    public static array $log = [];
}

class PlainProbeMiddleware
{
    public function __construct()
    {
        KernelProbe::$log[] = 'build plain';
    }

    public function handle($request, $next)
    {
        return $next($request);
    }
}

class TerminableProbeMiddleware
{
    public function __construct()
    {
        KernelProbe::$log[] = 'build terminable';
    }

    public function handle($request, $next)
    {
        return $next($request);
    }

    public function terminate($request, $response): void
    {
        KernelProbe::$log[] = 'terminate';
    }
}
