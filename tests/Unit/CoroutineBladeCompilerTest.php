<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Engine;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Component;
use Illuminate\View\ViewServiceProvider;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Swoole\Coroutine\ComponentViewFactory;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Coroutine\CoroutineApplication;
use Laravel\Octane\Swoole\Coroutine\CoroutineBladeCompiler;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionObject;
use ReflectionProperty;
use RuntimeException;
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
class CoroutineBladeCompilerTest extends TestCase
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

    public function test_an_app_booted_in_a_worker_uses_one_compiler_from_the_first_provider_on(): void
    {
        if (! class_exists(Coroutine::class)) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        mkdir($this->directory.'/bootstrap');
        file_put_contents($this->directory.'/bootstrap/app.php', '<?php return new '.Application::class.'('.var_export($this->directory, true).');');

        $factory = new class($this->directory) extends ApplicationFactory
        {
            public ?object $seenByProvider = null;

            public function bootstrap(Application $app, array $initialInstances = []): Application
            {
                $app->instance('files', new Filesystem);
                $app->instance('config', new Repository(['view' => ['paths' => [], 'compiled' => sys_get_temp_dir()]]));
                (new ViewServiceProvider($app))->register();
                $this->seenByProvider = $app->make('blade.compiler');

                return $app;
            }

            public function warm(Application $app, array $services = []): Application
            {
                return $app;
            }
        };

        $app = null;
        $previousContainer = Container::getInstance();
        $previousFacadeApp = Facade::getFacadeApplication();

        try {
            Coroutine\run(function () use ($factory, &$app): void {
                $app = $factory->createApplication();
            });
        } finally {
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacadeApp);
        }

        $this->assertInstanceOf(CoroutineBladeCompiler::class, $factory->seenByProvider);
        $this->assertSame($factory->seenByProvider, $app->make('blade.compiler'));
        $this->assertArrayHasKey('dynamic-component', $app->make('blade.compiler')->getClassComponentAliases());

        foreach ((new ReflectionObject($factory->seenByProvider))->getProperties() as $property) {
            $this->assertTrue($property->isDefault(), "\${$property->getName()} is a dynamic property.");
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

    public function test_a_directive_that_kept_the_compiler_from_boot_sees_the_view_that_is_compiled(): void
    {
        // Livewire makes the keys of @script and @assets blocks this way.
        $templates = $expected = [];

        for ($view = 0; $view < 20; $view++) {
            $templates["view-{$view}"] = "<i>{$view}</i>@viewpath";
            $expected["view-{$view}"] = "<i>{$view}</i>".hash('xxh128', $templates["view-{$view}"]);
        }

        $results = $this->renderInConcurrentRequests([$templates], function (Application $app): void {
            $compiler = $app->make('blade.compiler');
            $compiler->directive('viewpath', fn (): string => basename((string) $compiler->getPath(), '.blade.php'));
        });

        ksort($expected);
        ksort($results[0]);

        $this->assertSame($expected, $results[0]);
    }

    public function test_a_view_engine_that_wraps_the_blade_engine_is_protected_too(): void
    {
        // Sentry's view tracing does this.
        $templates = $expected = [];

        for ($view = 0; $view < 20; $view++) {
            $templates["view-{$view}"] = "<b>{$view}</b>{{ \$marker }}";
            $expected["view-{$view}"] = "<b>{$view}</b>view-{$view}";
        }

        $results = $this->renderInConcurrentRequests([$templates], function (Application $app): void {
            $resolver = $app->make('view.engine.resolver');
            $engine = $resolver->resolve('blade');

            $resolver->register('blade', fn (): Engine => new class($engine) implements Engine
            {
                public function __construct(private Engine $engine) {}

                public function get($path, array $data = [])
                {
                    return $this->engine->get($path, $data);
                }
            });
        });

        ksort($expected);
        ksort($results[0]);

        $this->assertSame($expected, $results[0]);
    }

    public function test_a_directive_can_compile_a_string_while_its_view_is_compiled(): void
    {
        $start = microtime(true);
        $results = $this->renderInConcurrentRequests([['one' => '@twice({{ $marker }})', 'two' => '<p>@twice({{ $marker }})</p>']], function (Application $app): void {
            $compiler = $app->make('blade.compiler');
            $compiler->directive('twice', fn (string $expression): string => str_repeat($compiler->compileString($expression), 2));
        });

        ksort($results[0]);

        $this->assertSame(['one' => 'oneone', 'two' => '<p>twotwo</p>'], $results[0]);
        $this->assertLessThan(2, microtime(true) - $start, 'A compile waited for itself.');
    }

    public function test_a_child_coroutine_can_compile_while_its_parent_waits_for_it(): void
    {
        file_put_contents($this->directory.'/views/child.blade.php', '<s>child</s>');

        $wait = new ReflectionProperty(CoroutineBladeCompiler::class, 'waitSeconds');
        $previousWait = $wait->getValue();
        $wait->setValue(null, 0.5);
        $template = '<u>@child</u>@viewpath';
        $waited = 0;

        try {
            $results = $this->renderInConcurrentRequests([['parent' => $template]], function (Application $app) use (&$waited): void {
                $compiler = $app->make('blade.compiler');
                $compiler->directive('viewpath', fn (): string => basename((string) $compiler->getPath(), '.blade.php'));
                $compiler->directive('child', function () use ($compiler, &$waited): string {
                    $done = new Channel(1);
                    $start = microtime(true);
                    $path = $this->directory.'/views/child.blade.php';

                    Coroutine::create(function () use ($compiler, $done, $path): void {
                        $compiler->compile($path);
                        $done->push(file_get_contents($compiler->getCompiledPath($path)));
                    });

                    $child = (string) $done->pop(3);
                    $waited = microtime(true) - $start;

                    return strstr($child, '<?php', true) ?: $child;
                });
            });
        } finally {
            $wait->setValue(null, $previousWait);
        }

        // The child used its own copy: the parent still compiles its own view.
        $this->assertSame(['parent' => '<u><s>child</s></u>'.hash('xxh128', $template)], $results[0]);
        $this->assertLessThan(0.9, $waited, 'The copy waited again.');
    }

    public function test_a_view_is_compiled_once_for_all_requests_that_wait_for_it(): void
    {
        file_put_contents($this->directory.'/views/shared.blade.php', '@count<p>{{ $marker }}</p>');
        touch($this->directory.'/views/shared.blade.php', time() - 60);

        $compiles = 0;
        $requests = [];

        for ($request = 0; $request < 20; $request++) {
            $requests["request-{$request}"] = "<b>{$request}</b>@include('shared')";
        }

        $results = $this->renderInConcurrentRequests([$requests, $requests], function (Application $app) use (&$compiles): void {
            $app->make('blade.compiler')->directive('count', function () use (&$compiles): string {
                $compiles++;

                return '';
            });
        });

        $this->assertSame('<b>7</b><p>request-7</p>', $results[0]['request-7']);
        $this->assertCount(20, array_unique($results[1]));
        $this->assertSame(1, $compiles);
    }

    public function test_an_unchanged_view_from_the_same_second_is_marked_as_compiled(): void
    {
        $compiler = $this->applicationWithViews()->make('blade.compiler');
        $path = $this->directory.'/views/inline.blade.php';
        file_put_contents($path, '<p>{{ $marker }}</p>');
        $compiler->compile($path);
        $compiled = $compiler->getCompiledPath($path);
        $contents = file_get_contents($compiled);
        $now = time();
        $second = $now - 60;
        touch($path, $second);
        touch($compiled, $second);
        $this->assertTrue($compiler->isExpired($path));

        $compiler->compile($path);

        $this->assertFalse($compiler->isExpired($path));
        $this->assertTrue(filemtime($compiled) === $second + 1 || filemtime($compiled) >= $now); // Laravel 10 and 11 write it again.
        $this->assertSame($contents, file_get_contents($compiled));
        $this->assertSame([$compiled], glob($this->directory.'/compiled/*'));

        // An edit right after it is newer again.
        touch($path, filemtime($compiled));
        clearstatcache();
        $this->assertTrue($compiler->isExpired($path));
    }

    public function test_a_view_that_changes_within_one_second_shows_each_change(): void
    {
        if (version_compare(Application::VERSION, '13.0.0', '>=')) {
            $this->markTestSkipped('Laravel 13 marks an unchanged view as compiled itself.');
        }

        $app = $this->applicationWithViews();
        $path = $this->directory.'/views/changing.blade.php';
        $shown = [];

        foreach (['a', 'b', 'c'] as $contents) {
            file_put_contents($path, $contents);
            clearstatcache();
            $app->make('view.engine.resolver')->forget('blade');

            // Two requests per change: the second one finds an unchanged view.
            $shown[] = $app->make('view')->file($path)->render();
            $app->make('view.engine.resolver')->forget('blade');
            $shown[] = $app->make('view')->file($path)->render();
        }

        $this->assertSame(['a', 'a', 'b', 'b', 'c', 'c'], $shown);
    }

    public function test_a_long_queue_of_new_views_still_uses_the_one_compiler(): void
    {
        $wait = new ReflectionProperty(CoroutineBladeCompiler::class, 'waitSeconds');
        $previousWait = $wait->getValue();
        $wait->setValue(null, 0.05);
        $templates = $expected = [];

        for ($view = 0; $view < 30; $view++) {
            $templates["view-{$view}"] = "<i>{$view}</i>@viewpath";
            $expected["view-{$view}"] = "<i>{$view}</i>".hash('xxh128', $templates["view-{$view}"]);
        }

        try {
            $results = $this->renderInConcurrentRequests([$templates], function (Application $app): void {
                $compiler = $app->make('blade.compiler');
                $compiler->directive('viewpath', function () use ($compiler): string {
                    Coroutine::sleep(0.01);

                    return basename((string) $compiler->getPath(), '.blade.php');
                });
            });
        } finally {
            $wait->setValue(null, $previousWait);
        }

        ksort($expected);
        ksort($results[0]);

        $this->assertSame($expected, $results[0]);
    }

    public function test_the_echo_format_of_a_mail_stays_in_its_own_request(): void
    {
        $compiler = $this->applicationWithViews()->make('blade.compiler');
        $path = $this->directory.'/views/page.blade.php';
        $seen = [];

        Coroutine\run(function () use ($compiler, $path, &$seen): void {
            Coroutine::create(function () use ($compiler, $path, &$seen): void {
                $compiler->usingEchoFormat('mail(%s)', function () use ($compiler, $path, &$seen): void {
                    Coroutine::sleep(0.01);
                    $seen['mail'] = [$compiler->compileString('{{ $x }}'), $compiler->getCompiledPath($path)];
                    $seen['nested'] = $compiler->usingEchoFormat('other(%s)', fn () => $compiler->compileString('{{ $x }}'));
                    $seen['mail again'] = $compiler->compileString('{{ $x }}');
                });
            });
            Coroutine::create(function () use ($compiler, $path, &$seen): void {
                $seen['page'] = [$compiler->compileString('{{ $x }}'), $compiler->getCompiledPath($path)];
            });
        });

        $this->assertSame('<?php echo mail($x); ?>', $seen['mail'][0]);
        $this->assertSame('<?php echo other($x); ?>', $seen['nested']);
        $this->assertSame('<?php echo mail($x); ?>', $seen['mail again']);
        $this->assertSame(['<?php echo e($x); ?>', $compiler->getCompiledPath($path)], $seen['page']);
        $this->assertSame('<?php echo e($x); ?>', $compiler->compileString('{{ $x }}'));
        $this->assertSame('', $compiler->compileString(null));

        // Laravel 12.70 and later keep the views of a mail in their own files.
        if (method_exists(BladeCompiler::class, 'getCompiledPath') && (new ReflectionMethod(BladeCompiler::class, 'getCompiledPath'))->class === BladeCompiler::class) {
            $this->assertNotSame($seen['page'][1], $seen['mail'][1]);
        }
    }

    public function test_a_failed_compile_does_not_block_the_next_one(): void
    {
        $compiler = $this->applicationWithViews()->make('blade.compiler');
        $compiler->directive('fail', fn () => throw new RuntimeException('No.'));
        $compiled = null;

        Coroutine\run(function () use ($compiler, &$compiled): void {
            try {
                $compiler->compileString('@fail');
            } catch (RuntimeException) {
            }

            $start = microtime(true);
            Coroutine::create(function () use ($compiler, &$compiled, $start): void {
                $compiled = [$compiler->compileString('<p>ok</p>'), microtime(true) - $start < 1];
            });
        });

        $this->assertSame(['<p>ok</p>', true], $compiled);
    }

    public function test_a_compiled_view_replaces_the_old_one_in_one_step(): void
    {
        $files = $this->compilerFiles($this->applicationWithViews());
        $path = $this->directory.'/compiled/view.php';
        file_put_contents($path, 'the old view');
        $reader = fopen($path, 'r');

        $this->assertSame(12, $files->put($path, 'the new view'));

        // Writing in place would empty the file under a request that reads it.
        $this->assertSame('the old view', stream_get_contents($reader));
        $this->assertSame('the new view', file_get_contents($path));
        fclose($reader);
    }

    public function test_an_app_filesystem_or_compiler_class_is_left_as_it_is(): void
    {
        $files = new class extends Filesystem {};

        $this->assertSame($files, $this->compilerFiles($this->applicationWithViews($files)));

        $own = new class(new Filesystem, $this->directory) extends BladeCompiler {};
        $app = new Application($this->directory);
        CoroutineBladeCompiler::install($app);
        $app->singleton('blade.compiler', fn () => $own);

        $this->assertSame($own, $app->make('blade.compiler'));
    }

    private function compilerFiles(Application $app): Filesystem
    {
        $compiler = $app->make('blade.compiler');

        return (new ReflectionProperty(BladeCompiler::class, 'files'))->getValue($compiler);
    }

    /**
     * Render each round's templates at the same time, one request each.
     *
     * @param  array<int, array<string, string>>  $rounds  marker => template
     * @param  (callable(Application): void)|null  $boot
     * @return array<int, array<string, string>> marker => output
     */
    private function renderInConcurrentRequests(array $rounds, ?callable $boot = null): array
    {
        if (! class_exists(Coroutine::class) || ! class_exists(Channel::class) || ! class_exists(Runtime::class)) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $base = $this->applicationWithViews();
        $boot && $boot($base);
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
        ComponentViewFactory::set();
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

        CoroutineBladeCompiler::install($app);
        (new ViewServiceProvider($app))->register();

        return $app;
    }
}
