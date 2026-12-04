<?php

namespace Laravel\Octane;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\Contracts\ServesStaticFiles;
use Laravel\Octane\Contracts\Worker as WorkerContract;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickReceived;
use Laravel\Octane\Events\TickTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Events\WorkerStarting;
use Laravel\Octane\Events\WorkerStopping;
use Laravel\Octane\Exceptions\TaskExceptionResult;
use Laravel\Octane\Swoole\TaskResult;
use RuntimeException;
use Throwable;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Coroutine\CoroutineApplication;
use Laravel\Octane\Swoole\Coroutine\LivewireCoroutineMutex;
use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Swoole\Coroutine;
use Illuminate\Support\Facades\Facade;

class Worker implements WorkerContract
{
    use DispatchesEvents;

    protected $requestHandledCallbacks = [];

    /**
     * The root application instance.
     *
     * @var \Illuminate\Foundation\Application
     */
    protected $app;

    public function __construct(
        protected ApplicationFactory $appFactory,
        protected Client $client
    ) {
    }

    /**
     * Boot / initialize the Octane worker.
     */
    public function boot(array $initialInstances = []): void
    {
        // First we will create an instance of the Laravel application that can serve as
        // the base container instance we will clone from on every request. This will
        // also perform the initial bootstrapping that's required by the framework.
        $this->app = $app = $this->appFactory->createApplication(
            array_merge(
                $initialInstances,
                [Client::class => $this->client],
            )
        );

        $this->dispatchEvent($app, new WorkerStarting($app));
    }

    /**
     * Handle an incoming request and send the response to the client.
     */
    public function handle(Request $request, RequestContext $context): void
    {
        if ($this->client instanceof ServesStaticFiles &&
            $this->client->canServeRequestAsStaticFile($request, $context)) {
            $this->client->serveStaticFile($request, $context);

            return;
        }

        // Clear resolved instances so Facades re-resolve from the current sandbox,
        // not cached instances from previous requests that hold stale container references.
        Facade::clearResolvedInstances();

        $scope = null;
        $sandbox = null;
        $inCoroutine = class_exists(Context::class) && Coroutine::getCid() > 0;

        if ($inCoroutine) {
            $scope = new RequestScope($this->app, $request);
            Context::set('octane.request_scope', $scope);

            $sandbox = Container::getInstance();

            if (! $sandbox instanceof CoroutineApplication) {
                $sandbox = new CoroutineApplication($this->app);
                Container::setInstance($sandbox);
            }

            Facade::setFacadeApplication($sandbox);
        } else {
            // We will clone the application instance so that we have a clean copy to switch
            // back to once the request has been handled. This allows us to easily delete
            // certain instances that got resolved / mutated during a previous request.
            $sandbox = clone $this->app;
            CurrentApplication::set($sandbox);
        }

        $gateway = new ApplicationGateway($this->app, $sandbox);

        try {
            $responded = false;

            ob_start();

            $response = $gateway->handle($request);

            $output = ob_get_contents();

            if (ob_get_level()) {
                ob_end_clean();
            }

            // Here we will actually hand the incoming request to the Laravel application so
            // it can generate a response. We'll send this response back to the client so
            // it can be returned to a browser. This gateway will also dispatch events.
            $this->client->respond(
                $context,
                $octaneResponse = new OctaneResponse($response, $output),
            );

            $responded = true;

            $this->invokeRequestHandledCallbacks($request, $response, $sandbox);

            $gateway->terminate($request, $response);
        } catch (Throwable $e) {
            $this->handleWorkerError($e, $sandbox, $request, $context, $responded);
        } finally {
            // Detach this coroutine's pooled connections FIRST — before any
            // call that could throw — but do NOT return them to the pool yet.
            // Statements the request still references must be destroyed while
            // these connections are idle: mysqlnd silently skips
            // COM_STMT_CLOSE when a connection is busy in another coroutine,
            // permanently leaking the statement server-side. (On the error
            // paths below the connections are still released, just without
            // the garbage-first ordering — a bounded, logged degradation.)
            $pooledConnections = [];
            $redisConnections = [];
            $dbManager = null;

            try {
                if ($inCoroutine) {
                    try {
                        $pooledConnections = $this->detachDatabaseConnectionsFromContext();
                    } catch (Throwable $detachException) {
                        error_log('⚠️ Failed to detach coroutine DB connections: '.$detachException->getMessage());
                    }

                    $dbManager = $sandbox->resolved('db') ? $sandbox->make('db') : null;

                    if ($sandbox->bound(LivewireCoroutineMutex::class)) {
                        $sandbox->make(LivewireCoroutineMutex::class)->releaseAllForCurrentCoroutine();
                    }

                    // Detached before flush() (whose scope purge would close them) but
                    // released only after the request is torn down, in the finally
                    // block below, like the database connections: with the Redis pool
                    // on, a socket returned earlier could be borrowed by another request
                    // while this request's teardown still used it.
                    $redisConnections = $this->detachCoroutineRedisConnections();
                }

                $shouldForgetViewEngines = ! $inCoroutine
                    || ($scope instanceof RequestScope && ($scope->has('view') || $scope->has(\Illuminate\Contracts\View\Factory::class)));

                $sandbox->flush();

                if ($shouldForgetViewEngines && $this->app->resolved('view.engine.resolver')) {
                    $viewEngineResolver = $this->app->make('view.engine.resolver');
                    $viewEngineResolver->forget('blade');
                    $viewEngineResolver->forget('php');
                }

                if ($inCoroutine) {
                    // Destructors triggered by flush() may have borrowed fresh
                    // pooled connections into context. Fold them into the
                    // deferred set before the context is cleared, or their
                    // pool slots would leak.
                    $pooledConnections = array_merge(
                        $pooledConnections,
                        $this->detachDatabaseConnectionsFromContext()
                    );

                    Context::clear();
                } else {
                    CurrentApplication::set($this->app);
                }

                // After the request handling process has completed we will unset some variables
                // plus reset the current application state back to its original state before
                // it was cloned. Then we will be ready for the next worker iteration loop.
                // $e is included: its trace args reference the request's object
                // graph (potentially PDO statements), which must die before the
                // connections below are released.
                unset($gateway, $sandbox, $scope, $context, $request, $response, $octaneResponse, $output, $e);

                if ($inCoroutine
                    && $pooledConnections !== []
                    && $this->requiresCycleCollectionBeforeRelease($pooledConnections)
                    && gc_status()['roots'] > 0) {
                    gc_collect_cycles();
                }
            } finally {
                $this->releaseDetachedDatabaseConnections($pooledConnections);
                $this->releaseDetachedRedisConnections($redisConnections);

                if ($inCoroutine) {
                    // A destructor run during teardown or gc above may have
                    // borrowed another pooled connection into context after
                    // the detach passes. Sweep again so it cannot orphan a
                    // pool slot.
                    try {
                        $this->releaseDetachedDatabaseConnections($this->detachDatabaseConnectionsFromContext());
                    } catch (Throwable $sweepException) {
                        error_log('⚠️ Failed to sweep late coroutine DB connections: '.$sweepException->getMessage());
                    }

                    // Keep pruning ALL pools once per request, as the removed
                    // DatabaseManager::releaseConnections() call used to, so
                    // pools for connections this request never touched still
                    // shed idle and over-age entries.
                    if ($dbManager && method_exists($dbManager, 'pruneIdleConnections')) {
                        try {
                            $dbManager->pruneIdleConnections();
                        } catch (Throwable $pruneException) {
                            error_log('⚠️ Failed to prune idle DB connections: '.$pruneException->getMessage());
                        }
                    }
                }
            }
        }
    }

    /**
     * Take the Redis connections the worker-level manager opened for this coroutine
     * out of its context, to be released once the request has been torn down.
     *
     * The manager keeps them in coroutine context so concurrent requests never
     * share a hooked phpredis socket. Without this they would only be dropped
     * when the context is cleared, leaving the sockets open in the meantime.
     *
     * @return array{0?: object, 1?: array}
     */
    protected function detachCoroutineRedisConnections(): array
    {
        try {
            if (! $this->app->resolved('redis')) {
                return [];
            }

            $redis = $this->app->make('redis');

            if (method_exists($redis, 'detachConnections')) {
                return [$redis, $redis->detachConnections()];
            }

            if (method_exists($redis, 'releaseConnections')) {
                $redis->releaseConnections();
            }
        } catch (Throwable $e) {
            error_log('⚠️ Failed to detach coroutine Redis connections: '.$e->getMessage());
        }

        return [];
    }

    /**
     * Return the request's detached Redis connections to the pool, or close them.
     *
     * @param  array  $detached
     * @return void
     */
    protected function releaseDetachedRedisConnections(array $detached): void
    {
        if ($detached === []) {
            return;
        }

        [$redis, $connections] = $detached;

        try {
            $redis->releaseDetachedConnections($connections);
        } catch (Throwable $e) {
            error_log('⚠️ Failed to release coroutine Redis connections: '.$e->getMessage());
        }
    }

    /**
     * Remove this coroutine's pooled DB connections from context without
     * releasing them yet.
     *
     * The caller must destroy the request's remaining object graph (and run
     * cycle collection) BEFORE handing these back via
     * releaseDetachedDatabaseConnections(). Once a connection re-enters the
     * pool another coroutine can be mid-query on it, and any PDOStatement
     * destroyed at that moment leaks its server-side prepared statement.
     *
     * @return array<int, array{0: \Laravel\Octane\Swoole\Database\DatabasePool, 1: mixed}>
     */
    protected function detachDatabaseConnectionsFromContext(): array
    {
        $detached = [];

        foreach (Context::all() as $key => $value) {
            if (! is_string($key) || ! str_ends_with($key, '.pool')) {
                continue;
            }

            $connectionKey = substr($key, 0, -strlen('.pool'));
            $connection = Context::get($connectionKey);

            if ($connection && $value instanceof \Laravel\Octane\Swoole\Database\DatabasePool) {
                $detached[] = [$value, $connection];
            }

            Context::delete($key);
            Context::delete($connectionKey);
        }

        return $detached;
    }

    /**
     * Determine whether any detached pooled connection could still have an
     * uncached PDOStatement trapped in userland cycle garbage.
     *
     * Connections that track uncached statements (MySqlStringBindingConnection)
     * return false when every query stayed inside their internal statement cache,
     * letting PHP's native Zend GC run on its normal root-buffer threshold
     * instead of paying a stop-the-world cycle scan on every request. Connections
     * that do not report statement tracking keep the conservative GC-before-release
     * behavior.
     *
     * @param  array<int, array{0: \Laravel\Octane\Swoole\Database\DatabasePool, 1: mixed}>  $pooledConnections
     */
    protected function requiresCycleCollectionBeforeRelease(array $pooledConnections): bool
    {
        foreach ($pooledConnections as [, $connection]) {
            if (! is_object($connection)
                || ! method_exists($connection, 'mayHaveUncachedStatements')
                || $connection->mayHaveUncachedStatements()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return detached pooled connections to their pools.
     *
     * @param  array<int, array{0: \Laravel\Octane\Swoole\Database\DatabasePool, 1: mixed}>  $pooledConnections
     */
    protected function releaseDetachedDatabaseConnections(array $pooledConnections): void
    {
        foreach ($pooledConnections as [$pool, $connection]) {
            try {
                $pool->release($connection);
            } catch (Throwable $e) {
                error_log('⚠️ Failed to release coroutine DB connection: '.$e->getMessage());
            }
        }
    }

    /**
     * Handle an incoming task.
     *
     * @param  mixed  $data
     * @return mixed
     */
    public function handleTask($data)
    {
        $result = false;

        // We will clone the application instance so that we have a clean copy to switch
        // back to once the request has been handled. This allows us to easily delete
        // certain instances that got resolved / mutated during a previous request.
        CurrentApplication::set($sandbox = clone $this->app);

        try {
            $this->dispatchEvent($sandbox, new TaskReceived($this->app, $sandbox, $data));

            $result = $data();

            $this->dispatchEvent($sandbox, new TaskTerminated($this->app, $sandbox, $data, $result));
        } catch (Throwable $e) {
            $this->dispatchEvent($sandbox, new WorkerErrorOccurred($e, $sandbox));

            return TaskExceptionResult::from($e);
        } finally {
            $sandbox->flush();

            // After the request handling process has completed we will unset some variables
            // plus reset the current application state back to its original state before
            // it was cloned. Then we will be ready for the next worker iteration loop.
            unset($sandbox);

            CurrentApplication::set($this->app);
        }

        return new TaskResult($result);
    }

    /**
     * Handle an incoming tick.
     */
    public function handleTick(): void
    {
        CurrentApplication::set($sandbox = clone $this->app);

        try {
            $this->dispatchEvent($sandbox, new TickReceived($this->app, $sandbox));
            $this->dispatchEvent($sandbox, new TickTerminated($this->app, $sandbox));
        } catch (Throwable $e) {
            $this->dispatchEvent($sandbox, new WorkerErrorOccurred($e, $sandbox));
        } finally {
            $sandbox->flush();

            unset($sandbox);

            CurrentApplication::set($this->app);
        }
    }

    /**
     * Handle an uncaught exception from the worker.
     */
    protected function handleWorkerError(
        Throwable $e,
        Application $app,
        Request $request,
        RequestContext $context,
        bool $hasResponded
    ): void {
        if (! $hasResponded) {
            $this->client->error($e, $app, $request, $context);
        }

        $this->dispatchEvent($app, new WorkerErrorOccurred($e, $app));
    }

    /**
     * Invoke the request handled callbacks.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @param  \Illuminate\Foundation\Application  $sandbox
     */
    protected function invokeRequestHandledCallbacks($request, $response, $sandbox): void
    {
        foreach ($this->requestHandledCallbacks as $callback) {
            $callback($request, $response, $sandbox);
        }
    }

    /**
     * Register a closure to be invoked when requests are handled.
     *
     * @return $this
     */
    public function onRequestHandled(Closure $callback)
    {
        $this->requestHandledCallbacks[] = $callback;

        return $this;
    }

    /**
     * Get the client instance being used by the worker.
     */
    public function getClient(): Client
    {
        return $this->client;
    }

    /**
     * Get the application instance being used by the worker.
     */
    public function application(): Application
    {
        if (! $this->app) {
            throw new RuntimeException('Worker has not booted. Unable to access application.');
        }

        return $this->app;
    }

    /**
     * Terminate the worker.
     */
    public function terminate(): void
    {
        $this->dispatchEvent($this->app, new WorkerStopping($this->app));
    }
}
