<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\View\Component;
use Illuminate\View\ViewServiceProvider;
use Laravel\Octane\Swoole\Coroutine\ComponentViewFactory;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Coroutine\CoroutineApplication;
use Laravel\Octane\Swoole\Coroutine\CoroutineBladeCompiler;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Swoole\Coroutine;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class ComponentViewFactoryTest extends TestCase
{
    private string $directory;

    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/octane-component-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/views', 0755, true);
        mkdir($this->directory.'/compiled', 0755, true);
        file_put_contents($this->directory.'/views/card.blade.php', 'user={{ $user }}');

        $this->previousContainer = Container::getInstance();
        Component::flushCache();
        Component::forgetFactory();
    }

    protected function tearDown(): void
    {
        Component::flushCache();
        Component::forgetFactory();
        Container::setInstance($this->previousContainer);
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_a_component_class_uses_the_view_factory_of_its_own_request(): void
    {
        $this->assertSame(
            ['alice' => 'user=alice', 'bob' => 'user=bob'],
            $this->renderCardInConcurrentRequests($this->application()),
        );
    }

    public function test_it_stays_in_place_after_a_request_ends(): void
    {
        $base = $this->application();

        // What the framework runs at the end of each request: it empties the static.
        Container::getInstance()->terminate();
        $this->assertInstanceOf(ComponentViewFactory::class, (new ReflectionProperty(Component::class, 'factory'))->getValue());

        $this->assertSame(
            ['alice' => 'user=alice', 'bob' => 'user=bob'],
            $this->renderCardInConcurrentRequests($base),
        );
    }

    public function test_a_new_request_puts_it_back_when_the_framework_empties_the_static_last(): void
    {
        $base = $this->application();
        Component::forgetFactory();

        $this->assertSame(
            ['alice' => 'user=alice', 'bob' => 'user=bob'],
            $this->renderCardInConcurrentRequests($base),
        );
    }

    private function renderCardInConcurrentRequests(Application $base): array
    {
        if (! class_exists(Coroutine::class)) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $output = [];

        Coroutine\run(function () use ($base, &$output): void {
            foreach (['alice' => 0.002, 'bob' => 0.004] as $user => $delay) {
                Coroutine::create(function () use ($base, $user, $delay, &$output): void {
                    Context::set('octane.request_scope', new RequestScope($base));
                    Container::getInstance()->make('view')->share('user', $user);
                    Coroutine::sleep($delay);

                    $card = new class extends Component
                    {
                        public function render()
                        {
                            return $this->view('card');
                        }
                    };

                    $output[$user] = $card->render()->render();

                    Coroutine::sleep(0.01);
                    Context::clear();
                });
            }
        });

        ksort($output);

        return $output;
    }

    private function application(): Application
    {
        $app = new Application($this->directory);

        $app->instance('config', new Repository([
            'view' => ['paths' => [$this->directory.'/views'], 'compiled' => $this->directory.'/compiled'],
        ]));
        $app->instance('files', new Filesystem);
        $app->singleton('events', fn ($app) => new Dispatcher($app));

        CoroutineBladeCompiler::install($app);
        (new ViewServiceProvider($app))->register();
        $app->make('view');

        Container::setInstance(new CoroutineApplication($app));
        ComponentViewFactory::set();

        return $app;
    }
}
