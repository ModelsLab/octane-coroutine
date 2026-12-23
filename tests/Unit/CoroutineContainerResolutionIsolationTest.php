<?php

namespace Tests\Unit;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context as LaravelContext;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Coroutine\CoroutineApplication;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Swoole\Coroutine;
use Tests\TestCase;

class CoroutineContainerResolutionIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Coroutine::class) || ! function_exists('Swoole\Coroutine\run')) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }
    }

    public function test_scoped_bindings_are_shared_within_a_request_but_not_between_requests(): void
    {
        $this->app->scoped(IsolationService::class);

        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            $first = $app->make(IsolationService::class);
            $first->value = $id;
            Coroutine::sleep(0.01);
            $second = $app->make(IsolationService::class);

            return [$first === $second, $second->value];
        });

        $this->assertSame(['a' => [true, 'a'], 'b' => [true, 'b'], 'c' => [true, 'c']], $results);
    }

    public function test_a_request_that_ends_does_not_drop_scoped_instances_of_the_others(): void
    {
        $this->app->scoped(IsolationService::class);

        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            $service = $app->make(IsolationService::class);

            if ($id === 'a') {
                // Let the other two resolve theirs first.
                Coroutine::sleep(0.005);

                // What FlushTemporaryContainerInstances does when a request ends.
                $this->app->forgetScopedInstances();
                $app->flush();

                return true;
            }

            Coroutine::sleep(0.02);

            return $app->make(IsolationService::class) === $service;
        });

        $this->assertSame(['a' => true, 'b' => true, 'c' => true], $results);
    }

    public function test_classes_with_the_scoped_attribute_do_not_become_worker_singletons(): void
    {
        if (! class_exists(Scoped::class)) {
            $this->markTestSkipped('The #[Scoped] attribute needs a newer framework.');
        }

        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            $app->make(ScopedByAttribute::class)->value ??= $id;
            Coroutine::sleep(0.01);

            return $app->make(ScopedByAttribute::class)->value;
        });

        $this->assertSame(['a' => 'a', 'b' => 'b', 'c' => 'c'], $results);
    }

    public function test_laravel_context_is_isolated(): void
    {
        if (! class_exists(\Illuminate\Log\Context\Repository::class)) {
            $this->markTestSkipped('Context needs Laravel 11.');
        }

        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            $before = LaravelContext::get('who');
            LaravelContext::add('who', $id);
            LaravelContext::addHidden('secret', $id);
            Coroutine::sleep(0.01);

            return [$before, LaravelContext::get('who'), LaravelContext::getHidden('secret')];
        });

        $this->assertSame(['a' => [null, 'a', 'a'], 'b' => [null, 'b', 'b'], 'c' => [null, 'c', 'c']], $results);
    }

    public function test_parameters_of_a_suspended_build_are_not_read_by_another_request(): void
    {
        $results = $this->concurrently(fn (CoroutineApplication $app, string $id) => [
            $app->make(NeedsSuspendingDependency::class, ['who' => $id])->who,
            $app->make(NeedsSuspendingDependency::class)->who,
        ]);

        $this->assertSame(['a' => ['a', 'default'], 'b' => ['b', 'default'], 'c' => ['c', 'default']], $results);
    }

    public function test_contextual_bindings_follow_the_request_that_is_building(): void
    {
        $this->app->when(ContextualA::class)->needs(IsolationContract::class)->give(fn () => new IsolationService('for-a'));
        $this->app->when(ContextualB::class)->needs(IsolationContract::class)->give(fn () => new IsolationService('for-b'));

        $results = $this->concurrently(fn (CoroutineApplication $app, string $id) => $app
            ->make($id === 'a' ? ContextualA::class : ContextualB::class)->service->value);

        $this->assertSame(['a' => 'for-a', 'b' => 'for-b', 'c' => 'for-b'], $results);
    }

    public function test_plain_bindings_see_the_current_request(): void
    {
        $this->app->bind('isolation.transient', fn ($app) => $app['request']->query('id'));

        $results = $this->concurrently(function (CoroutineApplication $app) {
            Coroutine::sleep(0.005);

            return $app->make('isolation.transient');
        });

        $this->assertSame(['a' => 'a', 'b' => 'b', 'c' => 'c'], $results);
    }

    public function test_bindings_keep_their_laravel_semantics_on_the_proxy(): void
    {
        $this->app->singleton(IsolationService::class);
        $this->app->bind(IsolationContract::class, IsolationService::class);
        $this->app->bind('isolation.with', fn ($app, $parameters) => $parameters['value'] ?? 'none');
        $this->app->extend(ScopedByAttribute::class, function ($object) {
            $object->extended = true;

            return $object;
        });
        $this->app->bind('isolation.fresh', fn () => new IsolationService('fresh'));

        $results = $this->concurrently(fn (CoroutineApplication $app) => [
            $app->make(IsolationContract::class) === $app->make(IsolationService::class),
            $app->make('isolation.with', ['value' => 7]),
            $app->make('isolation.with'),
            $app->make('isolation.fresh') === $app->make('isolation.fresh'),
            $app->make(ScopedByAttribute::class)->extended,
            $app->resolved('isolation.fresh'),
            method_exists($this->app, 'currentlyResolving') ? $app->currentlyResolving() : null,
        ]);

        $expected = [true, 7, 'none', false, true, true, null];
        $this->assertSame(['a' => $expected, 'b' => $expected, 'c' => $expected], $results);
    }

    public function test_a_binding_to_a_class_with_the_scoped_attribute_does_not_outlive_the_request(): void
    {
        if (! class_exists(\Illuminate\Container\Attributes\Scoped::class)) {
            $this->markTestSkipped('This Laravel version does not support it.');
        }

        $this->app->bind(IsolationContract::class, ScopedImplementation::class);

        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            // One after the other, not concurrently.
            Coroutine::sleep(['a' => 0.001, 'b' => 0.01, 'c' => 0.02][$id]);
            $first = $app->make(IsolationContract::class);

            return [$first->user, $first === $app->make(IsolationContract::class), $first === $app->make(ScopedImplementation::class)];
        });

        $this->assertSame(['a' => ['a', true, true], 'b' => ['b', true, true], 'c' => ['c', true, true]], $results);
    }

    public function test_scoped_accepts_a_closure(): void
    {
        if (! class_exists(\Illuminate\Container\Attributes\Scoped::class)) {
            $this->markTestSkipped('This Laravel version does not support it.');
        }

        $this->app->scoped(fn (): IsolationService => new IsolationService('from closure'));

        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            $service = $app->make(IsolationService::class);
            $value = $service->value;
            $service->value = $id;
            Coroutine::sleep(0.01);
            $app->make(SuspendingDependency::class);

            return [$value, $app->make(IsolationService::class)->value];
        });

        $this->assertSame(['a' => ['from closure', 'a'], 'b' => ['from closure', 'b'], 'c' => ['from closure', 'c']], $results);
    }

    public function test_a_resolved_scoped_instance_does_not_hide_parameters_or_contextual_bindings(): void
    {
        $this->app->scoped(IsolationService::class);
        $this->app->when(NeedsIsolationService::class)->needs(IsolationService::class)->give(fn () => new IsolationService('contextual'));

        $results = $this->concurrently(function (CoroutineApplication $app) {
            $shared = $app->make(IsolationService::class);

            return [
                $app->make(IsolationService::class, ['value' => 'parameter'])->value,
                $app->make(NeedsIsolationService::class)->service->value,
                $shared === $app->make(IsolationService::class),
            ];
        });

        $this->assertSame(['parameter', 'contextual', true], $results['a']);
    }

    public function test_a_later_registration_replaces_a_scoped_binding(): void
    {
        $this->app->scoped(IsolationService::class);
        $this->app->bind(IsolationService::class);
        $this->app->scoped(ScopedImplementation::class);
        $this->app->instance(ScopedImplementation::class, $replacement = new ScopedImplementation);

        $results = $this->concurrently(fn (CoroutineApplication $app) => [
            $app->make(IsolationService::class) !== $app->make(IsolationService::class),
            $app->make(ScopedImplementation::class) === $replacement,
        ]);

        $this->assertSame([true, true], $results['a']);
    }

    public function test_deferred_providers_work_from_the_first_resolution(): void
    {
        $this->app->addDeferredServices([
            'deferred.plain' => DeferredProbeProvider::class,
            'deferred.scoped' => DeferredProbeProvider::class,
        ]);

        $results = $this->concurrently(function (CoroutineApplication $app) {
            $scoped = $app->make('deferred.scoped');

            return [$scoped->value, $scoped === $app->make('deferred.scoped'), $app->make('deferred.plain')->value];
        });

        $this->assertSame(['a', true, 'configured'], $results['a']);
        $this->assertSame(['b', true, 'configured'], $results['b']);
    }

    public function test_callbacks_registered_later_apply_to_types_that_were_already_resolved(): void
    {
        $results = $this->concurrently(function (CoroutineApplication $app, string $id) {
            $before = $app->make(IsolationService::class)->value;

            if ($id === 'a') {
                $this->app->register(LateCallbackProvider::class);
            }

            return [$before, $app->make(IsolationService::class)->value];
        });

        $this->assertSame([null, 'late'], $results['a']);
    }

    public function test_a_coroutine_started_by_a_request_uses_the_scoped_instance_of_that_request(): void
    {
        $this->app->scoped(IsolationService::class);

        $results = $this->concurrently(function (CoroutineApplication $app) {
            $mine = $app->make(IsolationService::class);
            $done = new Coroutine\Channel(1);
            Coroutine::create(fn () => $done->push($app->make(IsolationService::class) === $mine));

            return $done->pop();
        });

        $this->assertSame(['a' => true, 'b' => true, 'c' => true], $results);
    }

    /**
     * Run the callback as three overlapping requests of one worker.
     */
    private function concurrently(callable $callback): array
    {
        $results = [];
        $failure = null;
        $proxy = new CoroutineApplication($this->app);
        $previous = \Illuminate\Container\Container::getInstance();
        \Illuminate\Container\Container::setInstance($proxy);
        LaravelContext::clearResolvedInstances();
        LaravelContext::setFacadeApplication($proxy);
        \Laravel\Octane\Swoole\Coroutine\FacadeCache::disable();

        try {
            \Swoole\Coroutine\run(function () use ($callback, $proxy, &$results, &$failure) {
                foreach (['a', 'b', 'c'] as $id) {
                    Coroutine::create(function () use ($callback, $proxy, $id, &$results, &$failure) {
                        try {
                            Context::set('octane.request_scope', new RequestScope($this->app, Request::create('/?id='.$id)));
                            $results[$id] = $callback($proxy, $id);
                        } catch (\Throwable $e) {
                            $failure = $e;
                        }
                    });
                }
            });
        } finally {
            \Illuminate\Container\Container::setInstance($previous);
            LaravelContext::setFacadeApplication($this->app);
        }

        if ($failure !== null) {
            throw $failure;
        }

        ksort($results);

        return $results;
    }
}

interface IsolationContract {}

class IsolationService implements IsolationContract
{
    public function __construct(public ?string $value = null) {}
}

#[Scoped]
class ScopedByAttribute
{
    public ?string $value = null;

    public bool $extended = false;
}

class SuspendingDependency
{
    public function __construct()
    {
        Coroutine::sleep(random_int(1, 5) / 1000);
    }
}

class NeedsSuspendingDependency
{
    public function __construct(public SuspendingDependency $dependency, public string $who = 'default') {}
}

class ContextualA
{
    public function __construct(public SuspendingDependency $dependency, public IsolationContract $service) {}
}

class ContextualB
{
    public function __construct(public SuspendingDependency $dependency, public IsolationContract $service) {}
}

#[Scoped]
class ScopedImplementation implements IsolationContract
{
    public ?string $user;

    public function __construct()
    {
        $this->user = app('request')->query('id');
    }
}

class NeedsIsolationService
{
    public function __construct(public IsolationService $service) {}
}

class DeferredProbeProvider extends \Illuminate\Support\ServiceProvider implements \Illuminate\Contracts\Support\DeferrableProvider
{
    public function register(): void
    {
        $this->app->bind('deferred.plain', fn () => new IsolationService);
        $this->app->scoped('deferred.scoped', fn ($app) => new IsolationService($app['request']->query('id')));
        $this->app->afterResolving('deferred.plain', function (IsolationService $service) {
            $service->value = 'configured';
        });
    }

    public function provides(): array
    {
        return ['deferred.plain', 'deferred.scoped'];
    }
}

class LateCallbackProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        $this->app->afterResolving(IsolationService::class, function (IsolationService $service) {
            $service->value = 'late';
        });
    }
}
