<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Component;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\ViewServiceProvider;
use Laravel\Octane\Swoole\Coroutine\ComponentViewFactory;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Coroutine\CoroutineApplication;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Runtime;

/**
 * BladeCompiler keeps the view it is compiling in $this->path. compile() sets
 * the path, reads the source (a hooked file read, so the coroutine yields),
 * then writes to getCompiledPath($this->getPath()). With one compiler shared
 * by every coroutine in a worker, a second request that compiled another view
 * meanwhile moved the path, and one view's compiled PHP landed in the other
 * view's cache file. In production Inertia's <x-inertia::app /> got
 * <x-inertia::head>'s code, so every page printed its head tags where the app
 * root belongs, until the container restarted.
 */
class RequestScopeBladeCompilerIsolationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/octane-blade-'.bin2hex(random_bytes(6));

        mkdir($this->directory.'/views', 0755, true);
        mkdir($this->directory.'/compiled', 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_blade_compiler_is_request_scoped_and_keeps_boot_time_directives(): void
    {
        $base = $this->applicationWithViews();
        $baseCompiler = $base->make('blade.compiler');
        $baseCompiler->directive('shout', fn (string $expression): string => "<?php echo strtoupper({$expression}); ?>");

        $sandbox = new CoroutineApplication($base);

        Context::set('octane.request_scope', new RequestScope($base));

        try {
            $scopedCompiler = $sandbox->make('blade.compiler');

            $this->assertInstanceOf(BladeCompiler::class, $scopedCompiler);
            $this->assertNotSame($baseCompiler, $scopedCompiler);
            $this->assertSame($scopedCompiler, $sandbox->make(BladeCompiler::class));
            $this->assertArrayHasKey('shout', $scopedCompiler->getCustomDirectives());

            $engine = $sandbox->make('view')->getEngineResolver()->resolve('blade');

            $this->assertInstanceOf(CompilerEngine::class, $engine);
            $this->assertSame($scopedCompiler, $engine->getCompiler());
            $this->assertSame($baseCompiler, $base->make('view')->getEngineResolver()->resolve('blade')->getCompiler());
        } finally {
            Context::clear();
        }

        Context::set('octane.request_scope', new RequestScope($base));

        try {
            $this->assertNotSame($scopedCompiler, $sandbox->make('blade.compiler'));
        } finally {
            Context::clear();
        }
    }

    public function test_concurrent_requests_compiling_different_inline_views_keep_their_own_compiled_code(): void
    {
        // Ten pairs of requests: each pair renders two inline templates (the
        // shape of Inertia's head and app components) that nothing has compiled
        // yet, at the same time.
        $templates = [];

        for ($round = 0; $round < 10; $round++) {
            $templates["head-{$round}"] = "<title>head {$round}</title>{{ \$marker }}";
            $templates["app-{$round}"] = "<div id=\"app\">app {$round}</div>{{ \$marker }}";
        }

        $expected = [];

        for ($round = 0; $round < 10; $round++) {
            $expected["head-{$round}"] = "<title>head {$round}</title>head-{$round}";
            $expected["app-{$round}"] = "<div id=\"app\">app {$round}</div>app-{$round}";
        }

        $results = $this->renderInConcurrentRequests([$templates]);

        ksort($expected);
        ksort($results[0]);

        $this->assertSame($expected, $results[0]);
    }

    public function test_concurrent_requests_rendering_the_same_new_inline_view_never_get_an_unfinished_file(): void
    {
        $tail = str_repeat('<p>x</p>', 2000);
        $rounds = [];
        $expected = [];

        for ($round = 0; $round < 30; $round++) {
            for ($request = 0; $request < 30; $request++) {
                $rounds[$round]["request-{$request}"] = "<div>same {$round}</div>{{ \$marker }}{$tail}";
                $expected[$round]["request-{$request}"] = md5("<div>same {$round}</div>request-{$request}{$tail}");
            }
        }

        $wrong = 0;

        foreach ($this->renderInConcurrentRequests($rounds) as $round => $results) {
            foreach ($results as $marker => $output) {
                $wrong += md5($output) === $expected[$round][$marker] ? 0 : 1;
            }
        }

        $this->assertSame(0, $wrong);
    }

    public function test_an_app_filesystem_class_stays_on_the_scoped_compiler(): void
    {
        $files = new class extends Filesystem {};
        $base = $this->applicationWithViews($files);
        $base->make('blade.compiler');

        Context::set('octane.request_scope', new RequestScope($base));

        try {
            $compiler = (new CoroutineApplication($base))->make('blade.compiler');

            $this->assertSame($files, (new ReflectionProperty($compiler, 'files'))->getValue($compiler));
        } finally {
            Context::clear();
        }
    }

    /**
     * Render each round's templates at the same time, one request each.
     *
     * @param  array<int, array<string, string>>  $rounds  marker => template
     * @return array<int, array<string, string>> marker => output
     */
    private function renderInConcurrentRequests(array $rounds): array
    {
        if (! class_exists(Coroutine::class) || ! class_exists(Channel::class) || ! class_exists(Runtime::class)) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $base = $this->applicationWithViews();
        $sandbox = new CoroutineApplication($base);
        $results = [];

        // Wire the globals the way OnWorkerStart does, with every hook on, so the
        // compiler's file reads and writes yield like they do in a worker.
        $previousContainer = Container::getInstance();
        $previousFacadeApp = Facade::getFacadeApplication();
        $cached = new ReflectionProperty(Facade::class, 'cached');
        $previousCached = $cached->getValue();
        $previousHookFlags = Runtime::getHookFlags();

        Container::setInstance($sandbox);
        Facade::setFacadeApplication($sandbox);
        Facade::clearResolvedInstances();
        $cached->setValue(null, false);
        Component::flushCache();
        ComponentViewFactory::install($base);
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

        try {
            Coroutine\run(function () use ($base, $rounds, &$results) {
                foreach ($rounds as $round => $templates) {
                    $done = new Channel(count($templates));

                    foreach ($templates as $marker => $template) {
                        Coroutine::create(function () use ($base, $done, $marker, $template) {
                            $scope = new RequestScope($base);
                            Context::set('octane.request_scope', $scope);

                            try {
                                $output = Blade::render($template, ['marker' => $marker]);
                            } catch (\Throwable $e) {
                                $output = get_class($e).': '.$e->getMessage();
                            }

                            $done->push([$marker, $output]);

                            $scope->clear();
                            Context::clear();
                        });
                    }

                    foreach ($templates as $ignored) {
                        [$marker, $output] = $done->pop();
                        $results[$round][$marker] = $output;
                    }
                }
            });
        } finally {
            Runtime::setHookFlags($previousHookFlags);
            $cached->setValue(null, $previousCached);
            Component::flushCache();
            Component::forgetFactory();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacadeApp);
            Container::setInstance($previousContainer);
        }

        return $results;
    }

    private function applicationWithViews(?Filesystem $files = null): Application
    {
        $app = new Application($this->directory);

        $app->instance('config', new Repository([
            'view' => [
                'paths' => [$this->directory.'/views'],
                'compiled' => $this->directory.'/compiled',
            ],
        ]));
        $app->instance('files', $files ?? new Filesystem);
        $app->singleton('events', fn ($app) => new Dispatcher($app));

        (new ViewServiceProvider($app))->register();

        return $app;
    }
}
