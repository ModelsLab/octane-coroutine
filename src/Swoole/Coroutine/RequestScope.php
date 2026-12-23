<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Cache\CacheManager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\QueueManager;
use Illuminate\Redis\RedisManager;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use ReflectionClass;
use ReflectionException;

/**
 * Lightweight per-request state storage for coroutine isolation.
 *
 * Instead of cloning the entire Application (~3-5MB) per request,
 * this class holds only the request-scoped bindings that need
 * per-coroutine isolation (request, session, auth, config, url, cookie).
 *
 * Most process-scoped bindings remain on the shared base application.
 * Managers that cache network clients are scoped because shared phpredis,
 * cURL, and filesystem/S3 handles are not safe to reuse across concurrent
 * coroutines in the same worker.
 */
class RequestScope
{
    /**
     * The request-scoped bindings for this coroutine.
     *
     * @var array<string, mixed>
     */
    private array $bindings = [];

    /**
     * Request-local binding definitions registered during the current request.
     *
     * @var array<string, array{concrete: mixed, shared: bool}>
     */
    private array $bindingDefinitions = [];

    /**
     * Resolved shared instances for request-local binding definitions.
     *
     * @var array<string, mixed>
     */
    private array $resolvedBindings = [];

    /**
     * Rebinding callbacks registered for request-scoped abstracts.
     *
     * @var array<string, list<\Closure>>
     */
    private array $reboundCallbacks = [];

    /**
     * Callbacks to run when this request terminates.
     *
     * @var list<callable|string>
     */
    private array $terminatingCallbacks = [];

    /**
     * The base application instance (shared, read-only reference).
     *
     * @var \Illuminate\Foundation\Application
     */
    private Application $app;

    /**
     * Whether the config has been cloned for copy-on-write.
     *
     * @var bool
     */
    private bool $configCloned = false;

    /**
     * Cached results for custom HTTP kernel subclass checks on already-loaded classes.
     *
     * @var array<string, bool>
     */
    private static array $httpKernelSubclassCache = [];

    /**
     * Bounded negative cache of non-class container keys (e.g. 'events', 'db')
     * that failed autoloading once, preventing repeated PSR-4 filesystem probes
     * on every container make() call.
     *
     * @var array<string, true>
     */
    private static array $nonAutoloadableKernelKeys = [];

    /**
     * Cached ReflectionProperty lookups keyed by "Class\0property".
     *
     * @var array<string, \ReflectionProperty|false>
     */
    private static array $propertyReflectionCache = [];

    /**
     * Cached ReflectionMethod lookups keyed by "Class\0method".
     *
     * @var array<string, \ReflectionMethod|false>
     */
    private static array $methodReflectionCache = [];

    /**
     * Determine whether an Octane RequestReceived listener can skip eagerly
     * resolving and resetting a request-scoped service in coroutine mode.
     *
     * In coroutine mode, RequestScope creates a fresh, already-clean isolated
     * clone lazily on first access. Eagerly calling $sandbox->make() inside a
     * RequestReceived listener forces RequestScope to clone and initialize
     * services the request never touches.
     */
    public static function hasUnresolvedScopedBinding(object $sandbox, string ...$keys): bool
    {
        if (! $sandbox instanceof CoroutineApplication) {
            return false;
        }

        $scope = Context::get('octane.request_scope');

        if (! $scope instanceof self) {
            return false;
        }

        foreach ($keys as $key) {
            if ($scope->has($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Create a new RequestScope instance.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @param  \Illuminate\Http\Request|null  $request
     * @return void
     */
    public function __construct(Application $app, ?Request $request = null)
    {
        $this->app = $app;

        if ($request !== null) {
            $this->bindings['request'] = $request;
        }

        $this->initializeSentryHubForCoroutine();
    }

    /**
     * Check if a binding exists in this request scope.
     *
     * @param  string  $key
     * @return bool
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->bindings);
    }

    /**
     * Get a binding from this request scope.
     *
     * @param  string  $key
     * @return mixed
     */
    public function get(string $key)
    {
        return $this->bindings[$key] ?? null;
    }

    /**
     * Set a binding in this request scope.
     *
     * For 'config', this triggers a copy-on-write clone on first mutation
     * so that config changes in one coroutine don't leak to others.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    public function set(string $key, $value): void
    {
        $this->bindings[$key] = $value;

        if ($key === 'config') {
            $this->configCloned = true;
        }
    }

    /**
     * Remove a binding from this request scope.
     *
     * @param  string  $key
     * @return void
     */
    public function forget(string $key): void
    {
        unset($this->bindings[$key], $this->bindingDefinitions[$key], $this->resolvedBindings[$key]);
    }

    /**
     * Register a rebinding callback that lives as long as this request.
     *
     * @param  string  $key
     * @param  \Closure  $callback
     * @return void
     */
    public function addReboundCallback(string $key, Closure $callback): void
    {
        $this->reboundCallbacks[$key][] = $callback;
    }

    /**
     * Register a callback to run when this request terminates.
     *
     * @param  callable|string  $callback
     * @return void
     */
    public function addTerminatingCallback($callback): void
    {
        $this->terminatingCallbacks[] = $callback;
    }

    /**
     * Get the request's terminating callback at the given position, if any.
     *
     * @param  int  $index
     * @return callable|string|null
     */
    public function terminatingCallback(int $index)
    {
        return $this->terminatingCallbacks[$index] ?? null;
    }

    /**
     * Get the request-local rebinding callbacks for the given abstract.
     *
     * @param  string  $key
     * @return list<\Closure>
     */
    public function reboundCallbacks(string $key): array
    {
        return $this->reboundCallbacks[$key] ?? [];
    }

    /**
     * Register a request-local binding.
     *
     * @param  string  $key
     * @param  mixed  $concrete
     * @param  bool  $shared
     * @return void
     */
    public function bind(string $key, $concrete = null, bool $shared = false): void
    {
        $this->bindingDefinitions[$key] = [
            'concrete' => $concrete ?? $key,
            'shared' => $shared,
        ];

        unset($this->resolvedBindings[$key], $this->bindings[$key]);
    }

    /**
     * Determine if a request-local binding exists.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasBinding(string $key): bool
    {
        return array_key_exists($key, $this->bindingDefinitions);
    }

    /**
     * Determine if a request-local binding has already been resolved.
     *
     * @param  string  $key
     * @return bool
     */
    public function resolvedBinding(string $key): bool
    {
        return array_key_exists($key, $this->resolvedBindings);
    }

    /**
     * Resolve a request-local binding definition.
     *
     * @param  string  $key
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @param  array<int|string, mixed>  $parameters
     * @return mixed
     */
    public function resolveBinding(string $key, Application $sandbox, array $parameters = [])
    {
        $definition = $this->bindingDefinitions[$key] ?? null;

        if ($definition === null) {
            return null;
        }

        if ($definition['shared'] && array_key_exists($key, $this->resolvedBindings)) {
            return $this->resolvedBindings[$key];
        }

        $concrete = $definition['concrete'];

        $resolved = match (true) {
            $concrete instanceof Closure => $concrete($sandbox, $parameters),
            is_string($concrete) && method_exists($sandbox, 'buildScopedConcrete') => $sandbox->buildScopedConcrete($concrete, $parameters),
            is_string($concrete) => $sandbox->make($concrete, $parameters),
            default => $concrete,
        };

        if ($definition['shared']) {
            $this->resolvedBindings[$key] = $resolved;
        }

        return $resolved;
    }

    /**
     * Ensure config is cloned for copy-on-write isolation.
     *
     * Call this before any config()->set() operation to ensure
     * the mutation only affects the current coroutine's config.
     *
     * @return void
     */
    public function ensureConfigCloned(): void
    {
        if ($this->configCloned) {
            return;
        }

        $this->bindings['config'] = $this->cloneConfig();
        $this->configCloned = true;
    }

    /**
     * Lazily resolve a request-scoped binding for the current coroutine.
     *
     * @param  string  $key
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    public function resolve(string $key, Application $sandbox)
    {
        if ($this->has($key)) {
            return $this->get($key);
        }

        $resolved = $this->resolveSpecializedBinding($key, $sandbox);

        if ($resolved !== null || $key === 'request') {
            $this->bindings[$key] = $resolved;
            $this->rememberAliasBindings($key, $resolved);
        }

        return $resolved;
    }

    /**
     * Resolve bindings that need specialized coroutine-aware instances.
     *
     * @param  string  $key
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function resolveSpecializedBinding(string $key, Application $sandbox)
    {
        return match ($key) {
            \Illuminate\Contracts\Http\Kernel::class, \Illuminate\Foundation\Http\Kernel::class => $this->createHttpKernel($sandbox),
            'Lab404\\Impersonate\\Services\\ImpersonateManager' => class_exists($key) ? $this->createLab404ImpersonateManager($sandbox) : null,
            'Laravel\\Socialite\\Contracts\\Factory', 'Laravel\\Socialite\\SocialiteManager' => class_exists('Laravel\\Socialite\\SocialiteManager') ? $this->createSocialiteManager($sandbox) : null,
            'Diglactic\\Breadcrumbs\\Manager' => class_exists($key) ? $this->createBreadcrumbsManager($sandbox) : null,
            'sentry', 'Sentry\\State\\HubInterface' => $this->isSentryHubBinding($key) ? $this->createSentryHub() : null,
            'Sentry\\Laravel\\Tracing\\Middleware' => class_exists($key) ? $this->createSentryTracingMiddleware() : null,
            'auth' => $this->createAuthManager($sandbox),
            \Illuminate\Bus\Dispatcher::class => $this->createBusDispatcher($sandbox),
            'auth.driver' => $this->createAuthDriver($sandbox),
            'cache', \Illuminate\Contracts\Cache\Factory::class => $this->createCacheManager($sandbox),
            'cache.store', \Illuminate\Contracts\Cache\Repository::class => $this->createCacheStore($sandbox),
            \Illuminate\Cache\RateLimiter::class => $this->createRateLimiter($sandbox),
            'config' => $this->cloneConfig(),
            'cookie' => $this->createCookieJar(),
            'db.transactions' => new DatabaseTransactionsManager,
            DeferredCallbackCollection::class => new DeferredCallbackCollection,
            'gate', \Illuminate\Contracts\Auth\Access\Gate::class, \Illuminate\Auth\Access\Gate::class => $this->createGate($sandbox),
            'filesystem', FilesystemManager::class, \Illuminate\Contracts\Filesystem\Factory::class => $this->createFilesystemManager($sandbox),
            'filesystem.disk', \Illuminate\Contracts\Filesystem\Filesystem::class => $this->createFilesystemDisk($sandbox),
            'filesystem.cloud', \Illuminate\Contracts\Filesystem\Cloud::class => $this->createFilesystemCloud($sandbox),
            \Inertia\ResponseFactory::class => $this->createInertiaResponseFactory(),
            'log', \Psr\Log\LoggerInterface::class => $this->createLogManager($sandbox),
            'queue', QueueManager::class, \Illuminate\Contracts\Queue\Factory::class, \Illuminate\Contracts\Queue\Monitor::class => $this->createQueueManager($sandbox),
            'queue.connection', \Illuminate\Contracts\Queue\Queue::class => $this->createQueueConnection($sandbox),
            'redirect' => $this->createRedirector($sandbox),
            'redis', \Illuminate\Contracts\Redis\Factory::class => $this->createRedisManager($sandbox),
            'request', \Illuminate\Http\Request::class, \Symfony\Component\HttpFoundation\Request::class => $this->get('request'),
            'router', \Illuminate\Routing\Router::class, \Illuminate\Contracts\Routing\BindingRegistrar::class, \Illuminate\Contracts\Routing\Registrar::class => $this->createRouter($sandbox),
            'session' => $this->createSessionManager($sandbox),
            'session.store' => $this->createSessionStore($sandbox),
            'translator', \Illuminate\Contracts\Translation\Translator::class, \Illuminate\Translation\Translator::class => $this->createTranslator($sandbox),
            \Illuminate\Session\Middleware\StartSession::class => $this->createStartSessionMiddleware($sandbox),
            'url' => $this->createUrlGenerator($sandbox),
            \Illuminate\Foundation\Vite::class => $this->createVite(),
            'blade.compiler', \Illuminate\View\Compilers\BladeCompiler::class => $this->createBladeCompiler(),
            'view', \Illuminate\Contracts\View\Factory::class => $this->createViewFactory($sandbox),
            \Illuminate\Routing\Contracts\CallableDispatcher::class => new \Illuminate\Routing\CallableDispatcher($sandbox),
            \Illuminate\Routing\Contracts\ControllerDispatcher::class => new \Illuminate\Routing\ControllerDispatcher($sandbox),
            \Illuminate\Contracts\Routing\ResponseFactory::class => $this->createResponseFactory($sandbox),
            default => $this->isHttpKernelSubclass($key) ? $this->createHttpKernel($sandbox) : null,
        };
    }

    /**
     * Determine if the binding is Lab404's impersonation manager.
     *
     * Lab404 stores the application instance in a private property and uses it
     * later to resolve auth, request, session, events, and cookies. In coroutine
     * mode the base singleton would otherwise keep talking to worker-level auth
     * while session() writes to the coroutine-local session.
     */
    protected function isLab404ImpersonateManagerBinding(string $key): bool
    {
        return $key === 'Lab404\\Impersonate\\Services\\ImpersonateManager'
            && class_exists($key);
    }

    /**
     * Create Lab404's impersonation manager with the coroutine sandbox app.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return object
     */
    protected function createLab404ImpersonateManager(Application $sandbox): object
    {
        $manager = 'Lab404\\Impersonate\\Services\\ImpersonateManager';

        return new $manager($sandbox);
    }

    /**
     * Determine if the binding is Laravel Socialite's manager/factory.
     *
     * Socialite caches provider instances on a singleton manager. Providers keep
     * the current request and session state for OAuth state validation, so the
     * manager must be sandbox-bound and its per-driver cache must be empty for
     * every coroutine request.
     */
    protected function isSocialiteFactoryBinding(string $key): bool
    {
        return in_array($key, [
            'Laravel\\Socialite\\Contracts\\Factory',
            'Laravel\\Socialite\\SocialiteManager',
        ], true) && class_exists('Laravel\\Socialite\\SocialiteManager');
    }

    /**
     * Create a coroutine-local Socialite manager.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return object
     */
    protected function createSocialiteManager(Application $sandbox): object
    {
        $factory = 'Laravel\\Socialite\\Contracts\\Factory';
        $managerClass = 'Laravel\\Socialite\\SocialiteManager';

        if ($this->app->bound($factory) && is_object($baseManager = $this->app->make($factory))) {
            $manager = clone $baseManager;
        } elseif ($this->app->bound($managerClass) && is_object($baseManager = $this->app->make($managerClass))) {
            $manager = clone $baseManager;
        } else {
            $manager = new $managerClass($sandbox);
        }

        if (method_exists($manager, 'setContainer')) {
            $manager->setContainer($sandbox);
        } else {
            $this->setObjectProperty($manager, 'app', $sandbox);
            $this->setObjectProperty($manager, 'container', $sandbox);
            $this->setObjectProperty($manager, 'config', $sandbox->make('config'));
        }

        if (method_exists($manager, 'forgetDrivers')) {
            $manager->forgetDrivers();
        } else {
            $this->setObjectProperty($manager, 'drivers', []);
        }

        return $manager;
    }

    /**
     * Determine if the binding is Diglactic Breadcrumbs' manager.
     *
     * The package registers callbacks during boot on a singleton manager, but
     * the same object also owns a mutable generator and a router reference used
     * to inspect the current route. In coroutine mode those runtime pieces must
     * be fresh for each request.
     */
    protected function isBreadcrumbsManagerBinding(string $key): bool
    {
        return $key === 'Diglactic\\Breadcrumbs\\Manager'
            && class_exists($key);
    }

    /**
     * Create a coroutine-local Breadcrumbs manager.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return object
     */
    protected function createBreadcrumbsManager(Application $sandbox): object
    {
        $managerClass = 'Diglactic\\Breadcrumbs\\Manager';
        $generatorClass = 'Diglactic\\Breadcrumbs\\Generator';

        if ($this->app->bound($managerClass) && is_object($baseManager = $this->app->make($managerClass))) {
            $manager = clone $baseManager;
        } else {
            return new $managerClass(
                $this->createBreadcrumbsGenerator($sandbox, $generatorClass),
                $sandbox->make('router'),
                $sandbox->make(\Illuminate\Contracts\View\Factory::class),
            );
        }

        $this->setObjectProperty($manager, 'generator', $this->createBreadcrumbsGenerator($sandbox, $generatorClass));
        $this->setObjectProperty($manager, 'router', $sandbox->make('router'));
        $this->setObjectProperty($manager, 'viewFactory', $sandbox->make(\Illuminate\Contracts\View\Factory::class));
        $this->setObjectProperty($manager, 'route', null);

        return $manager;
    }

    /**
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @param  class-string  $generatorClass
     * @return object
     */
    protected function createBreadcrumbsGenerator(Application $sandbox, string $generatorClass): object
    {
        if ($sandbox->bound($generatorClass)) {
            return $sandbox->make($generatorClass);
        }

        return new $generatorClass;
    }

    /**
     * Install a coroutine-aware proxy for Sentry's static current hub.
     *
     * The Sentry PHP SDK keeps the active hub in a static property. Sentry's
     * Laravel Octane integration pushes/pops scopes around requests, which is
     * safe for sequential workers but can corrupt scope stacks when multiple
     * Swoole coroutines run in the same worker. The proxy stays global while
     * delegating every SDK call to a hub stored in the current coroutine context.
     */
    protected function initializeSentryHubForCoroutine(): void
    {
        if (! $this->app->bound('sentry') && ! $this->app->bound('Sentry\\State\\HubInterface')) {
            return;
        }

        if (! class_exists('Sentry\\SentrySdk')
            || ! interface_exists('Sentry\\State\\HubInterface')
            || ! class_exists('Sentry\\State\\Hub')) {
            return;
        }

        $currentHub = \Sentry\SentrySdk::getCurrentHub();

        if (! $currentHub instanceof SentryHubProxy) {
            $currentHub = new SentryHubProxy($currentHub);
            \Sentry\SentrySdk::setCurrentHub($currentHub);
        }

        $currentHub->seedCurrentCoroutineHub();
    }

    /**
     * Determine if the binding is Sentry's hub/facade binding.
     */
    protected function isSentryHubBinding(string $key): bool
    {
        return in_array($key, [
            'sentry',
            'Sentry\\State\\HubInterface',
        ], true)
            && class_exists('Sentry\\SentrySdk')
            && interface_exists('Sentry\\State\\HubInterface');
    }

    /**
     * Resolve the global Sentry proxy. Its method calls delegate to the
     * coroutine-local hub seeded when the request scope was created.
     *
     * @return object
     */
    protected function createSentryHub(): object
    {
        $this->initializeSentryHubForCoroutine();

        return \Sentry\SentrySdk::getCurrentHub();
    }

    /**
     * Determine if the binding is Sentry's tracing middleware.
     */
    protected function isSentryTracingMiddlewareBinding(string $key): bool
    {
        return $key === 'Sentry\\Laravel\\Tracing\\Middleware'
            && class_exists($key);
    }

    /**
     * Create a fresh Sentry tracing middleware for the current request.
     *
     * Sentry registers this middleware as a singleton and stores the active
     * transaction, app span, and route-match flag on the object. Those fields
     * must not be shared by concurrent coroutines.
     *
     * @return object
     */
    protected function createSentryTracingMiddleware(): object
    {
        $middlewareClass = 'Sentry\\Laravel\\Tracing\\Middleware';
        $continueAfterResponse = true;

        if ($this->app->bound($middlewareClass) && is_object($baseMiddleware = $this->app->make($middlewareClass))) {
            $configured = $this->getObjectProperty($baseMiddleware, 'continueAfterResponse');

            if (is_bool($configured)) {
                $continueAfterResponse = $configured;
            }
        }

        $middleware = new $middlewareClass($continueAfterResponse);

        $this->setObjectProperty($middleware, 'transaction', null);
        $this->setObjectProperty($middleware, 'appSpan', null);
        $this->setObjectProperty($middleware, 'bootedTimestamp', null);
        $this->setObjectProperty($middleware, 'didRouteMatch', false);

        return $middleware;
    }

    /**
     * Determine if the binding is an HTTP kernel implementation.
     */
    protected function isHttpKernelBinding(string $key): bool
    {
        return $key === \Illuminate\Contracts\Http\Kernel::class
            || $key === \Illuminate\Foundation\Http\Kernel::class
            || $this->isHttpKernelSubclass($key);
    }

    /**
     * Determine if a non-standard container key is a custom Http\Kernel subclass
     * without repeatedly invoking the PSR-4 autoloader for container aliases
     * like 'events' or 'db'.
     */
    protected function isHttpKernelSubclass(string $key): bool
    {
        if (isset(self::$httpKernelSubclassCache[$key])) {
            return self::$httpKernelSubclassCache[$key];
        }

        if (class_exists($key, false)) {
            return self::$httpKernelSubclassCache[$key] = is_subclass_of($key, \Illuminate\Foundation\Http\Kernel::class);
        }

        if (isset(self::$nonAutoloadableKernelKeys[$key])) {
            return false;
        }

        if (class_exists($key)) {
            return self::$httpKernelSubclassCache[$key] = is_subclass_of($key, \Illuminate\Foundation\Http\Kernel::class);
        }

        if (count(self::$nonAutoloadableKernelKeys) < 512) {
            self::$nonAutoloadableKernelKeys[$key] = true;
        }

        return false;
    }

    /**
     * Store equivalent aliases for scoped objects so repeated resolution
     * within one request returns the same request-local instance.
     *
     * @param  string  $key
     * @param  mixed  $resolved
     * @return void
     */
    protected function rememberAliasBindings(string $key, $resolved): void
    {
        match ($key) {
            \Illuminate\Contracts\Http\Kernel::class,
            \Illuminate\Foundation\Http\Kernel::class => is_object($resolved) ? $this->storeScopedAliases([
                \Illuminate\Contracts\Http\Kernel::class,
                \Illuminate\Foundation\Http\Kernel::class,
                $resolved::class,
            ], $resolved) : null,
            'request',
            \Illuminate\Http\Request::class,
            \Symfony\Component\HttpFoundation\Request::class => $this->storeScopedAliases([
                'request',
                \Illuminate\Http\Request::class,
                \Symfony\Component\HttpFoundation\Request::class,
            ], $resolved),
            'router',
            \Illuminate\Routing\Router::class,
            \Illuminate\Contracts\Routing\BindingRegistrar::class,
            \Illuminate\Contracts\Routing\Registrar::class => $this->storeScopedAliases([
                'router',
                \Illuminate\Routing\Router::class,
                \Illuminate\Contracts\Routing\BindingRegistrar::class,
                \Illuminate\Contracts\Routing\Registrar::class,
            ], $resolved),
            'view',
            \Illuminate\Contracts\View\Factory::class => $this->storeScopedAliases([
                'view',
                \Illuminate\Contracts\View\Factory::class,
            ], $resolved),
            'blade.compiler',
            \Illuminate\View\Compilers\BladeCompiler::class => $this->storeScopedAliases([
                'blade.compiler',
                \Illuminate\View\Compilers\BladeCompiler::class,
            ], $resolved),
            'translator',
            \Illuminate\Contracts\Translation\Translator::class,
            \Illuminate\Translation\Translator::class => $this->storeScopedAliases([
                'translator',
                \Illuminate\Contracts\Translation\Translator::class,
                \Illuminate\Translation\Translator::class,
            ], $resolved),
            'Laravel\\Socialite\\Contracts\\Factory',
            'Laravel\\Socialite\\SocialiteManager' => $this->storeScopedAliases([
                'Laravel\\Socialite\\Contracts\\Factory',
                'Laravel\\Socialite\\SocialiteManager',
            ], $resolved),
            'Diglactic\\Breadcrumbs\\Manager' => $this->storeScopedAliases([
                'Diglactic\\Breadcrumbs\\Manager',
            ], $resolved),
            'sentry',
            'Sentry\\State\\HubInterface' => $this->storeScopedAliases([
                'sentry',
                'Sentry\\State\\HubInterface',
            ], $resolved),
            'Sentry\\Laravel\\Tracing\\Middleware' => $this->storeScopedAliases([
                'Sentry\\Laravel\\Tracing\\Middleware',
            ], $resolved),
            DeferredCallbackCollection::class => $this->storeScopedAliases([
                DeferredCallbackCollection::class,
            ], $resolved),
            'filesystem',
            FilesystemManager::class,
            \Illuminate\Contracts\Filesystem\Factory::class => $this->storeScopedAliases([
                'filesystem',
                FilesystemManager::class,
                \Illuminate\Contracts\Filesystem\Factory::class,
            ], $resolved),
            'filesystem.disk',
            \Illuminate\Contracts\Filesystem\Filesystem::class => $this->storeScopedAliases([
                'filesystem.disk',
                \Illuminate\Contracts\Filesystem\Filesystem::class,
            ], $resolved),
            'filesystem.cloud',
            \Illuminate\Contracts\Filesystem\Cloud::class => $this->storeScopedAliases([
                'filesystem.cloud',
                \Illuminate\Contracts\Filesystem\Cloud::class,
            ], $resolved),
            'queue',
            QueueManager::class,
            \Illuminate\Contracts\Queue\Factory::class,
            \Illuminate\Contracts\Queue\Monitor::class => $this->storeScopedAliases([
                'queue',
                QueueManager::class,
                \Illuminate\Contracts\Queue\Factory::class,
                \Illuminate\Contracts\Queue\Monitor::class,
            ], $resolved),
            'queue.connection',
            \Illuminate\Contracts\Queue\Queue::class => $this->storeScopedAliases([
                'queue.connection',
                \Illuminate\Contracts\Queue\Queue::class,
            ], $resolved),
            default => (is_object($resolved) && $this->isHttpKernelSubclass($key))
                ? $this->storeScopedAliases([
                    \Illuminate\Contracts\Http\Kernel::class,
                    \Illuminate\Foundation\Http\Kernel::class,
                    $resolved::class,
                ], $resolved)
                : null,
        };
    }

    /**
     * Store a resolved instance under multiple equivalent keys.
     *
     * @param  array<int, string>  $aliases
     * @param  mixed  $resolved
     * @return void
     */
    protected function storeScopedAliases(array $aliases, $resolved): void
    {
        foreach ($aliases as $alias) {
            $this->bindings[$alias] = $resolved;
        }
    }

    /**
     * Check if config has been cloned in this scope.
     *
     * @return bool
     */
    public function isConfigCloned(): bool
    {
        return $this->configCloned;
    }

    /**
     * Get all bindings in this request scope.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->bindings;
    }

    /**
     * Clear all bindings and release references.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->releaseScopedResources();

        $this->bindings = [];
        $this->bindingDefinitions = [];
        $this->resolvedBindings = [];
        $this->reboundCallbacks = [];
        $this->terminatingCallbacks = [];
        $this->configCloned = false;
    }

    /**
     * Close request-local managers that can otherwise keep sockets alive after
     * the coroutine finishes.
     *
     * @return void
     */
    private function releaseScopedResources(): void
    {
        if ($this->bindings === [] && $this->resolvedBindings === []) {
            return;
        }

        $seen = [];

        foreach ($this->bindings as $resource) {
            if (! is_object($resource)) {
                continue;
            }

            $objectId = spl_object_id($resource);
            if (isset($seen[$objectId])) {
                continue;
            }

            $seen[$objectId] = true;
            $this->releaseScopedResource($resource);
        }

        foreach ($this->resolvedBindings as $resource) {
            if (! is_object($resource)) {
                continue;
            }

            $objectId = spl_object_id($resource);
            if (isset($seen[$objectId])) {
                continue;
            }

            $seen[$objectId] = true;
            $this->releaseScopedResource($resource);
        }
    }

    /**
     * Release a single request-scoped manager.
     *
     * @param  object  $resource
     * @return void
     */
    private function releaseScopedResource(object $resource): void
    {
        try {
            if ($resource instanceof RedisManager) {
                foreach ($this->redisConnectionNames() as $name) {
                    $resource->purge($name);
                }

                return;
            }

            if ($resource instanceof CacheManager) {
                if ($resource::class === CacheManager::class) {
                    $stores = $this->getObjectProperty($resource, 'stores');

                    if ($stores === []) {
                        return;
                    }

                    if (is_array($stores)) {
                        foreach (array_keys($stores) as $store) {
                            $resource->forgetDriver($store);
                        }

                        return;
                    }
                }

                foreach ($this->cacheStoreNames() as $store) {
                    $resource->forgetDriver($store);
                }

                return;
            }

            if ($resource instanceof FilesystemManager) {
                $this->releaseFilesystemManager($resource);

                return;
            }

            if ($resource instanceof QueueManager) {
                $this->releaseQueueManager($resource);

                return;
            }

            if ($resource instanceof SessionManager) {
                $resource->forgetDrivers();
            }
        } catch (\Throwable $e) {
            error_log('⚠️ Failed to release request-scoped resource: '.$e->getMessage());
        }
    }

    /**
     * @return array<int, string>
     */
    private function redisConnectionNames(): array
    {
        $redisConfig = $this->app->make('config')->get('database.redis', []);

        if (! is_array($redisConfig)) {
            return ['default'];
        }

        $names = array_filter(array_keys($redisConfig), static function ($name) use ($redisConfig) {
            return is_array($redisConfig[$name] ?? null)
                && ! in_array($name, ['client', 'options', 'clusters'], true);
        });

        return array_values($names ?: ['default']);
    }

    /**
     * @return array<int, string>
     */
    private function cacheStoreNames(): array
    {
        $config = $this->app->make('config');
        $stores = $config->get('cache.stores', []);
        $default = $config->get('cache.default');
        $names = is_array($stores) ? array_keys($stores) : [];

        if (is_string($default) && $default !== '') {
            $names[] = $default;
        }

        return array_values(array_unique(array_filter($names, 'is_string')));
    }

    /**
     * @return array<int, string>
     */
    private function queueConnectionNames(): array
    {
        $config = $this->app->make('config');
        $connections = $config->get('queue.connections', []);
        $default = $config->get('queue.default');
        $names = is_array($connections) ? array_keys($connections) : [];

        if (is_string($default) && $default !== '') {
            $names[] = $default;
        }

        return array_values(array_unique(array_filter($names, 'is_string')));
    }

    /**
     * @return array<int, string>
     */
    private function filesystemDiskNames(): array
    {
        $config = $this->app->make('config');
        $disks = $config->get('filesystems.disks', []);
        $default = $config->get('filesystems.default');
        $cloud = $config->get('filesystems.cloud');
        $names = is_array($disks) ? array_keys($disks) : [];

        if (is_string($default) && $default !== '') {
            $names[] = $default;
        }

        if (is_string($cloud) && $cloud !== '') {
            $names[] = $cloud;
        }

        return array_values(array_unique(array_filter($names, 'is_string')));
    }

    /**
     * Get the base application reference.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function getApp(): Application
    {
        return $this->app;
    }

    /**
     * Clone the current configuration repository for copy-on-write semantics.
     *
     * @return mixed
     */
    protected function cloneConfig()
    {
        return clone $this->app->make('config');
    }

    /**
     * Create an isolated auth manager bound to the coroutine sandbox.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createAuthManager(Application $sandbox)
    {
        $auth = clone $this->app->make('auth');

        if (method_exists($auth, 'setApplication')) {
            $auth->setApplication($sandbox);
        }

        $this->rebindAuthCustomCreators($auth);

        if (method_exists($auth, 'resolveUsersUsing')) {
            $auth->resolveUsersUsing(fn ($guard = null) => $auth->guard($guard)->user());
        }

        if (method_exists($auth, 'forgetGuards')) {
            $auth->forgetGuards();
        }

        return $auth;
    }

    /**
     * Rebind custom guard creators cloned from the base AuthManager.
     *
     * Auth::viaRequest() registers a closure that reads $this->app['request'].
     * Cloning the AuthManager does not rebind that closure's $this, so custom
     * request guards would keep using the worker's base request unless we bind
     * those creators to the coroutine-local clone.
     *
     * @param  object  $auth
     * @return void
     */
    protected function rebindAuthCustomCreators(object $auth): void
    {
        $customCreators = $this->getObjectProperty($auth, 'customCreators');

        if (! is_array($customCreators)) {
            return;
        }

        foreach ($customCreators as $driver => $creator) {
            if (! $creator instanceof Closure) {
                continue;
            }

            $reflection = new \ReflectionFunction($creator);
            if ($reflection->isStatic()) {
                continue;
            }

            // Only rebind creators the AuthManager itself closed over.
            // Auth::viaRequest() builds its closure inside AuthManager, so $this
            // is the manager and rebinding is exactly what makes the
            // coroutine-local request visible to the guard.
            //
            // A creator registered by a service provider is a different animal:
            // Sanctum's guard extension calls $this->createGuard(), where $this
            // is the SanctumServiceProvider. Rebinding it to the AuthManager
            // routes that call through AuthManager::__call, which forwards to
            // the default guard and throws "Method
            // Lab404\Impersonate\Guard\SessionGuard::createGuard does not
            // exist" on every sanctum-authenticated request.
            if (! $reflection->getClosureThis() instanceof AuthManager) {
                continue;
            }

            $bound = $creator->bindTo($auth, $auth::class);
            if ($bound instanceof Closure) {
                $customCreators[$driver] = $bound;
            }
        }

        $this->setObjectProperty($auth, 'customCreators', $customCreators);
    }

    /**
     * Create the coroutine-local default auth guard.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createAuthDriver(Application $sandbox)
    {
        $auth = $this->resolve('auth', $sandbox);

        return $auth?->guard();
    }

    /**
     * Create an isolated cookie jar for the current coroutine.
     *
     * @return mixed
     */
    protected function createCookieJar()
    {
        $cookie = clone $this->app->make('cookie');

        if (method_exists($cookie, 'flushQueuedCookies')) {
            $cookie->flushQueuedCookies();
        }

        return $cookie;
    }

    /**
     * Create an isolated session manager bound to the coroutine sandbox.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createSessionManager(Application $sandbox)
    {
        $session = clone $this->app->make('session');

        if (method_exists($session, 'setContainer')) {
            $session->setContainer($sandbox);
        }

        if (method_exists($session, 'forgetDrivers')) {
            $session->forgetDrivers();
        }

        $this->setObjectProperty($session, 'config', $sandbox->make('config'));

        return $session;
    }

    /**
     * Create the coroutine-local session store via the isolated session manager.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createSessionStore(Application $sandbox)
    {
        $session = $this->resolve('session', $sandbox);

        return $session?->driver();
    }

    /**
     * Create an isolated translator for the current coroutine.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createTranslator(Application $sandbox)
    {
        $translator = clone $this->app->make('translator');
        $config = $sandbox->make('config');

        if (method_exists($translator, 'setLocale')) {
            $translator->setLocale($config->get('app.locale'));
        }

        if (method_exists($translator, 'setFallback')) {
            $translator->setFallback($config->get('app.fallback_locale'));
        }

        return $translator;
    }

    /**
     * Create an isolated StartSession middleware bound to the coroutine sandbox.
     *
     * StartSession is registered as a singleton in Laravel, so resolving it from the
     * shared base container would pin a worker-level SessionManager into the web stack.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Session\Middleware\StartSession
     */
    protected function createStartSessionMiddleware(Application $sandbox): \Illuminate\Session\Middleware\StartSession
    {
        return new \Illuminate\Session\Middleware\StartSession(
            $this->resolve('session', $sandbox),
            static fn () => $sandbox->make(\Illuminate\Contracts\Cache\Factory::class),
        );
    }

    /**
     * Create an isolated HTTP kernel bound to the coroutine sandbox and router.
     *
     * The framework kernel is registered as a singleton and captures the shared
     * router in its constructor. In coroutine mode we need a per-request clone
     * so kernel request timestamps and router state are not shared.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createHttpKernel(Application $sandbox)
    {
        $base = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);

        // An application's own kernel may override termination; leave it alone.
        $kernel = $base::class === \Illuminate\Foundation\Http\Kernel::class
            ? HttpKernel::fromKernel($base)
            : clone $base;

        if (method_exists($kernel, 'setApplication')) {
            $kernel->setApplication($sandbox);
        } else {
            $this->setObjectProperty($kernel, 'app', $sandbox);
        }

        $this->setObjectProperty($kernel, 'router', $sandbox->make('router'));
        $this->setObjectProperty($kernel, 'requestStartedAt', null);
        $this->invokeObjectMethod($kernel, 'syncMiddlewareToRouter');

        return $kernel;
    }

    /**
     * Create an isolated router bound to the coroutine sandbox.
     *
     * The shared router stores the current request and current route on mutable
     * instance properties, so concurrent requests must not reuse the same object.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Routing\Router
     */
    protected function createRouter(Application $sandbox): \Illuminate\Routing\Router
    {
        return new ScopedRouter($this->app->make('router'), $sandbox);
    }

    /**
     * Create an isolated Redis manager for the current coroutine.
     *
     * phpredis persistent sockets are process-shared by persistent_id.
     * In coroutine mode that means concurrent requests in one worker can
     * contend on the same socket. The coroutine-local manager disables
     * persistence so each request gets its own short-lived connection.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createRedisManager(Application $sandbox)
    {
        $redis = clone $this->app->make('redis');

        $this->setObjectProperty($redis, 'app', $sandbox);
        $this->setObjectProperty($redis, 'connections', []);
        $this->setObjectProperty($redis, 'config', $this->createCoroutineRedisConfig($sandbox));

        return $redis;
    }

    /**
     * Create an isolated cache manager for the current coroutine.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createCacheManager(Application $sandbox)
    {
        $cache = clone $this->app->make('cache');

        $this->setObjectProperty($cache, 'app', $sandbox);
        $this->setObjectProperty($cache, 'stores', []);

        return $cache;
    }

    /**
     * Create the coroutine-local default cache repository.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createCacheStore(Application $sandbox)
    {
        $cache = $this->resolve('cache', $sandbox);

        return $cache?->store();
    }

    /**
     * Create a coroutine-local rate limiter.
     *
     * The framework registers RateLimiter as a singleton that captures a cache
     * Repository at boot. That Repository holds a RedisStore pointing at the
     * worker-level Redis manager, so every concurrent request would throttle
     * through one shared phpredis socket. Swoole binds a hooked socket to the
     * coroutine that first reads from it and kills the worker when a second
     * coroutine touches it, and because the scheduler raises that error rather
     * than throwing it through the calling frame, a fail-open try/catch around
     * the limiter cannot save the request.
     *
     * The base limiter is cloned rather than rebuilt so named limiters that
     * were registered with RateLimiter::for() during boot survive; only the
     * cache repository is swapped for the coroutine-local one.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createRateLimiter(Application $sandbox)
    {
        $limiterClass = \Illuminate\Cache\RateLimiter::class;

        $cache = $this->resolve('cache', $sandbox);

        if ($cache === null) {
            return null;
        }

        $repository = $cache->driver(
            $sandbox->make('config')->get('cache.limiter')
        );

        if ($this->app->bound($limiterClass)
            && ($base = $this->app->make($limiterClass)) instanceof $limiterClass) {
            $limiter = clone $base;

            $this->setObjectProperty($limiter, 'cache', $repository);

            return $limiter;
        }

        return new $limiterClass($repository);
    }

    /**
     * Create an isolated filesystem manager for the current coroutine.
     *
     * FilesystemManager caches disk instances. S3 disks keep an AWS S3 client,
     * which in turn owns a Guzzle CurlMultiHandler. Sharing those handles across
     * coroutines can fatal while one request is still uploading.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Filesystem\FilesystemManager
     */
    protected function createFilesystemManager(Application $sandbox): FilesystemManager
    {
        $filesystem = clone $this->app->make('filesystem');

        $this->setObjectProperty($filesystem, 'app', $sandbox);
        $this->setObjectProperty($filesystem, 'disks', []);

        return $filesystem;
    }

    /**
     * Create the coroutine-local default filesystem disk.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createFilesystemDisk(Application $sandbox)
    {
        $filesystem = $this->resolve('filesystem', $sandbox);

        return $filesystem?->disk();
    }

    /**
     * Create the coroutine-local default cloud filesystem disk.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createFilesystemCloud(Application $sandbox)
    {
        $filesystem = $this->resolve('filesystem', $sandbox);

        return $filesystem?->cloud();
    }

    /**
     * Create an isolated queue manager for the current coroutine.
     *
     * QueueManager caches resolved queue connections. RedisQueue then keeps a
     * Redis factory reference. Sharing either object lets concurrent requests
     * talk through the same phpredis coroutine socket.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Queue\QueueManager
     */
    protected function createQueueManager(Application $sandbox): QueueManager
    {
        $queue = clone $this->app->make('queue');

        $this->setObjectProperty($queue, 'connections', []);
        $queue->setApplication($sandbox);
        $this->registerCoroutineQueueConnectors($queue, $sandbox);

        return $queue;
    }

    /**
     * Create the coroutine-local default queue connection.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createQueueConnection(Application $sandbox)
    {
        $queue = $this->resolve('queue', $sandbox);

        return $queue?->connection();
    }

    /**
     * Rebind framework queue connectors that capture the application instance.
     *
     * @param  \Illuminate\Queue\QueueManager  $queue
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return void
     */
    protected function registerCoroutineQueueConnectors(QueueManager $queue, Application $sandbox): void
    {
        if (class_exists(\Illuminate\Queue\Connectors\NullConnector::class)) {
            $queue->addConnector('null', static fn () => new \Illuminate\Queue\Connectors\NullConnector);
        }

        if (class_exists(\Illuminate\Queue\Connectors\SyncConnector::class)) {
            $queue->addConnector('sync', static fn () => new \Illuminate\Queue\Connectors\SyncConnector);
        }

        if (class_exists(\Illuminate\Queue\Connectors\DeferredConnector::class)) {
            $queue->addConnector('deferred', static fn () => new \Illuminate\Queue\Connectors\DeferredConnector);
        }

        if (class_exists(\Illuminate\Queue\Connectors\BackgroundConnector::class)) {
            $queue->addConnector('background', static fn () => new \Illuminate\Queue\Connectors\BackgroundConnector);
        }

        if (class_exists(\Illuminate\Queue\Connectors\FailoverConnector::class)) {
            $queue->addConnector('failover', fn () => $this->createFailoverQueueConnector($queue, $sandbox));
        }

        if (class_exists(\Illuminate\Queue\Connectors\DatabaseConnector::class)) {
            $queue->addConnector('database', static fn () => new \Illuminate\Queue\Connectors\DatabaseConnector($sandbox->make('db')));
        }

        if (class_exists(\Illuminate\Queue\Connectors\RedisConnector::class)) {
            $queue->addConnector('redis', fn () => new \Illuminate\Queue\Connectors\RedisConnector($this->resolve('redis', $sandbox)));
        }

        if (class_exists(\Illuminate\Queue\Connectors\BeanstalkdConnector::class)) {
            $queue->addConnector('beanstalkd', static fn () => new \Illuminate\Queue\Connectors\BeanstalkdConnector);
        }

        if (class_exists(\Illuminate\Queue\Connectors\SqsConnector::class)) {
            $queue->addConnector('sqs', static fn () => new \Illuminate\Queue\Connectors\SqsConnector);
        }
    }

    /**
     * Create a failover connector across Laravel versions.
     *
     * @param  \Illuminate\Queue\QueueManager  $queue
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return object
     */
    protected function createFailoverQueueConnector(QueueManager $queue, Application $sandbox): object
    {
        $class = \Illuminate\Queue\Connectors\FailoverConnector::class;
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $parameters = [$queue];

        if (($constructor?->getNumberOfParameters() ?? 0) >= 2) {
            $parameters[] = $sandbox->make(EventDispatcher::class);
        }

        return $reflection->newInstanceArgs($parameters);
    }

    /**
     * Release resolved queue connections owned by the request scope.
     *
     * @param  \Illuminate\Queue\QueueManager  $queue
     * @return void
     */
    protected function releaseQueueManager(QueueManager $queue): void
    {
        if (method_exists($queue, 'purge')) {
            foreach ($this->queueConnectionNames() as $name) {
                $queue->purge($name);
            }
        }

        $this->setObjectProperty($queue, 'connections', []);
    }

    /**
     * Release resolved filesystem disks owned by the request scope.
     *
     * @param  \Illuminate\Filesystem\FilesystemManager  $filesystem
     * @return void
     */
    protected function releaseFilesystemManager(FilesystemManager $filesystem): void
    {
        if (method_exists($filesystem, 'forgetDisk')) {
            foreach ($this->filesystemDiskNames() as $name) {
                $filesystem->forgetDisk($name);
            }
        }

        $this->setObjectProperty($filesystem, 'disks', []);
    }

    /**
     * Create an isolated Inertia response factory for the current coroutine.
     *
     * @return \Inertia\ResponseFactory
     */
    protected function createInertiaResponseFactory(): \Inertia\ResponseFactory
    {
        return new \Inertia\ResponseFactory;
    }

    /**
     * Create a bus dispatcher bound to the current request.
     *
     * dispatch(...)->afterResponse() and Bus::batch() register a terminating callback on
     * the dispatcher's container. On the worker's singleton that is the base application,
     * whose terminating list is never cleared and runs at the end of every request: each
     * after-response job ran again at the end of every later request on the worker. A
     * clone holding the request's container keeps the callback with this request. A fake
     * (Bus::fake()) is not a Dispatcher and stays shared.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Bus\Dispatcher|null
     */
    protected function createBusDispatcher(Application $sandbox): ?\Illuminate\Bus\Dispatcher
    {
        $dispatcher = $this->app->make(\Illuminate\Bus\Dispatcher::class);

        if (! $dispatcher instanceof \Illuminate\Bus\Dispatcher) {
            return null;
        }

        $dispatcher = clone $dispatcher;
        $this->setObjectProperty($dispatcher, 'container', $sandbox);

        return $dispatcher;
    }

    /**
     * Create an isolated Vite instance for the current coroutine.
     *
     * Vite records every asset @vite renders in its preloaded-assets list, and
     * AddLinkHeadersForPreloadedAssets turns that list into the Link header. On
     * the shared singleton, concurrent requests appended to one list and the
     * FlushVite listener emptied it whenever another request started, so a page
     * shipped another page's preload links or none. The clone keeps boot-time
     * configuration (build directory, nonce, resolvers) with an empty list.
     *
     * Vite::flush() only exists from Laravel 12.10, so the list is reset directly.
     *
     * @return \Illuminate\Foundation\Vite
     */
    protected function createVite(): \Illuminate\Foundation\Vite
    {
        $vite = clone $this->app->make(\Illuminate\Foundation\Vite::class);

        (function () {
            $this->preloadedAssets = [];
        })->call($vite);

        return $vite;
    }

    /**
     * Create an isolated view factory for the current coroutine.
     *
     * The base view factory keeps shared data and render-state arrays on the
     * instance. Cloning preserves boot-time composers and shared globals while
     * isolating per-request calls to share() and Blade render bookkeeping.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Contracts\View\Factory
     */
    protected function createViewFactory(Application $sandbox): \Illuminate\Contracts\View\Factory
    {
        /** @var \Illuminate\View\Factory $view */
        $view = clone $this->app->make('view');
        $view->setContainer($sandbox);
        $view->share('__env', $view);
        $view->share('app', $sandbox);
        $view->flushState();

        if (method_exists($view, 'getEngineResolver')) {
            $this->setObjectProperty($view, 'engines', $this->createEngineResolver($view->getEngineResolver(), $sandbox));
        }

        return $view;
    }

    /**
     * Create an isolated Blade compiler for the current coroutine.
     *
     * BladeCompiler keeps the view it is compiling in $path. compile() sets the
     * path, reads the source file, then writes to getCompiledPath($this->path).
     * The read is a hooked file call, so the coroutine yields in between. On the
     * shared compiler a concurrent request that compiled another view meanwhile
     * moved the path, and one view's compiled PHP was written into the other
     * view's cache file, where it stayed until the cache was cleared. The clone
     * keeps boot-time directives, components and precompilers, and starts with
     * empty per-compile state.
     *
     * @return \Illuminate\View\Compilers\BladeCompiler|null
     */
    protected function createBladeCompiler(): ?\Illuminate\View\Compilers\BladeCompiler
    {
        if (! $this->app->bound('blade.compiler')) {
            return null;
        }

        $compiler = $this->app->make('blade.compiler');

        if (! $compiler instanceof \Illuminate\View\Compilers\BladeCompiler) {
            return null;
        }

        $compiler = clone $compiler;

        foreach ([
            'path' => null,
            'footer' => [],
            'rawBlocks' => [],
            'firstCaseInSwitch' => true,
            'forElseCounter' => 0,
            'lastSection' => null,
            'lastFragment' => null,
        ] as $property => $value) {
            $this->setObjectProperty($compiler, $property, $value);
        }

        // An app's own filesystem class is left as it is.
        $files = $this->getObjectProperty($compiler, 'files');

        if (is_object($files) && $files::class === \Illuminate\Filesystem\Filesystem::class) {
            $this->setObjectProperty($compiler, 'files', new CompiledViewFiles);
        }

        return $compiler;
    }

    /**
     * Create an engine resolver whose Blade engine uses the coroutine's compiler.
     *
     * The cloned view factory still pointed at the worker's EngineResolver, so
     * every coroutine rendered through one CompilerEngine and one BladeCompiler.
     * The engine also tracks the views it is rendering (for error messages) and
     * which compiled views it has already checked. The Blade engine is built
     * lazily from the worker's engine, so a package's engine subclass is kept,
     * and the worker's resolver is never changed. Other engines stay shared:
     * the PHP and file engines hold no per-render state.
     *
     * @param  \Illuminate\View\Engines\EngineResolver  $baseResolver
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\View\Engines\EngineResolver
     */
    protected function createEngineResolver(\Illuminate\View\Engines\EngineResolver $baseResolver, Application $sandbox): \Illuminate\View\Engines\EngineResolver
    {
        $resolvers = $this->getObjectProperty($baseResolver, 'resolvers');

        if (! is_array($resolvers) || ! isset($resolvers['blade'])) {
            return $baseResolver;
        }

        $resolver = clone $baseResolver;

        $resolver->register('blade', function () use ($baseResolver, $sandbox) {
            // The worker's engine is only a template. Resolving it once (instead of
            // calling the framework's resolver per request) keeps Laravel 10, whose
            // resolver registers a terminating callback on the worker app, from
            // adding one callback for every request.
            $engine = clone $baseResolver->resolve('blade');

            if ($engine instanceof \Illuminate\View\Engines\CompilerEngine
                && ($compiler = $sandbox->make('blade.compiler')) instanceof \Illuminate\View\Compilers\CompilerInterface) {
                $this->setObjectProperty($engine, 'compiler', $compiler);
                $this->setObjectProperty($engine, 'lastCompiled', []);
                $this->setObjectProperty($engine, 'compiledOrNotExpired', []);
            }

            return $engine;
        });

        return $resolver;
    }

    /**
     * Create an isolated log manager for the current coroutine.
     *
     * Log::shareContext() mutates worker-level state on the shared manager.
     * Reset resolved channels and shared context so each coroutine gets a
     * clean logger view while reusing the worker-level logging config.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createLogManager(Application $sandbox)
    {
        $log = clone $this->app->make('log');

        if (method_exists($log, 'setApplication')) {
            $log->setApplication($sandbox);
        }

        $this->setObjectProperty($log, 'channels', []);
        $this->setObjectProperty($log, 'sharedContext', []);

        return $log;
    }

    /**
     * Create a redirector bound to the coroutine sandbox.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Routing\Redirector
     */
    /**
     * Create the coroutine-local authorization gate.
     *
     * Laravel registers the Gate as a singleton whose user resolver closes over
     * the application instance that built it — the base worker app, which never
     * has an authenticated user. Stock Octane papers over this by cloning the
     * application per request and re-pointing the Gate at the clone
     * (GiveNewApplicationInstanceToAuthorizationGate). Coroutine mode does not
     * clone the app, so without this the Gate keeps resolving null and every
     * policy check fails closed: $this->authorize() throws
     * AuthorizationException and the request 403s even though the user is
     * authenticated and owns the record.
     *
     * Cloning preserves registered abilities, policies and before/after
     * callbacks; only the container and the user resolver are re-pointed at the
     * coroutine's own auth.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createGate(Application $sandbox)
    {
        $base = $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class);

        $gate = clone $base;

        if (method_exists($gate, 'setContainer')) {
            $gate->setContainer($sandbox);
        }

        $this->setObjectProperty($gate, 'userResolver', static function () use ($sandbox) {
            $auth = $sandbox->make('auth');

            return $auth ? $auth->user() : null;
        });

        return $gate;
    }

    protected function createRedirector(Application $sandbox): \Illuminate\Routing\Redirector
    {
        $redirector = new \Illuminate\Routing\Redirector($sandbox->make('url'));

        if ($sandbox->bound('session.store')) {
            $redirector->setSession($sandbox->make('session.store'));
        }

        return $redirector;
    }

    /**
     * Create a response factory bound to the coroutine sandbox.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return \Illuminate\Routing\ResponseFactory
     */
    protected function createResponseFactory(Application $sandbox): \Illuminate\Routing\ResponseFactory
    {
        return new \Illuminate\Routing\ResponseFactory(
            $sandbox->make(\Illuminate\Contracts\View\Factory::class),
            $sandbox->make('redirect'),
        );
    }

    /**
     * Create an isolated URL generator for the current coroutine.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return mixed
     */
    protected function createUrlGenerator(Application $sandbox)
    {
        $url = clone $this->app->make('url');

        if (($request = $this->get('request')) instanceof Request && method_exists($url, 'setRequest')) {
            $url->setRequest($request);
        }

        if (method_exists($url, 'setSessionResolver')) {
            $url->setSessionResolver(static fn () => $sandbox->make('session'));
        }

        if (method_exists($url, 'setKeyResolver')) {
            $url->setKeyResolver(static function () use ($sandbox) {
                $config = $sandbox->make('config');

                return [$config->get('app.key'), ...($config->get('app.previous_keys') ?? [])];
            });
        }

        return $url;
    }

    /**
     * Prepare Redis configuration for a coroutine-local manager.
     *
     * @param  \Illuminate\Foundation\Application  $sandbox
     * @return array<string, mixed>
     */
    protected function createCoroutineRedisConfig(Application $sandbox): array
    {
        $redisConfig = $sandbox->make('config')->get('database.redis');

        if (! is_array($redisConfig)) {
            return [];
        }

        foreach ($redisConfig as $name => $connection) {
            if (! is_array($connection) || in_array($name, ['client', 'options', 'clusters'], true)) {
                continue;
            }

            if (($connection['persistent'] ?? false) !== true) {
                continue;
            }

            $redisConfig[$name]['persistent'] = false;
            unset($redisConfig[$name]['persistent_id']);
        }

        return $redisConfig;
    }

    /**
     * Set a protected property on an object and its parent classes.
     *
     * @param  object  $object
     * @param  string  $property
     * @param  mixed  $value
     * @return void
     */
    protected function setObjectProperty(object $object, string $property, $value): void
    {
        $instanceProperty = $this->resolvePropertyReflection($object::class, $property);

        if ($instanceProperty === null) {
            return;
        }

        try {
            $instanceProperty->setValue($object, $value);
        } catch (ReflectionException) {
            // If the implementation changes upstream, fall back gracefully.
        }
    }

    /**
     * Get a protected property from an object and its parent classes.
     *
     * @param  object  $object
     * @param  string  $property
     * @return mixed
     */
    protected function getObjectProperty(object $object, string $property)
    {
        $instanceProperty = $this->resolvePropertyReflection($object::class, $property);

        if ($instanceProperty === null) {
            return null;
        }

        try {
            return $instanceProperty->getValue($object);
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * Invoke a protected method on an object when upstream does not expose it.
     *
     * @param  object  $object
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     * @return mixed
     */
    protected function invokeObjectMethod(object $object, string $method, array $parameters = [])
    {
        $instanceMethod = $this->resolveMethodReflection($object::class, $method);

        if ($instanceMethod === null) {
            return null;
        }

        try {
            return $instanceMethod->invokeArgs($object, $parameters);
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * Resolve and cache a ReflectionProperty along a class hierarchy.
     *
     * @param  class-string  $class
     */
    private function resolvePropertyReflection(string $class, string $property): ?\ReflectionProperty
    {
        $cacheKey = $class."\0".$property;

        if (array_key_exists($cacheKey, self::$propertyReflectionCache)) {
            $cached = self::$propertyReflectionCache[$cacheKey];

            return $cached === false ? null : $cached;
        }

        try {
            $reflection = new ReflectionClass($class);

            while (! $reflection->hasProperty($property) && $reflection->getParentClass()) {
                $reflection = $reflection->getParentClass();
            }

            if (! $reflection->hasProperty($property)) {
                self::$propertyReflectionCache[$cacheKey] = false;

                return null;
            }

            return self::$propertyReflectionCache[$cacheKey] = $reflection->getProperty($property);
        } catch (ReflectionException) {
            self::$propertyReflectionCache[$cacheKey] = false;

            return null;
        }
    }

    /**
     * Resolve and cache a ReflectionMethod along a class hierarchy.
     *
     * @param  class-string  $class
     */
    private function resolveMethodReflection(string $class, string $method): ?\ReflectionMethod
    {
        $cacheKey = $class."\0".$method;

        if (array_key_exists($cacheKey, self::$methodReflectionCache)) {
            $cached = self::$methodReflectionCache[$cacheKey];

            return $cached === false ? null : $cached;
        }

        try {
            $reflection = new ReflectionClass($class);

            while (! $reflection->hasMethod($method) && $reflection->getParentClass()) {
                $reflection = $reflection->getParentClass();
            }

            if (! $reflection->hasMethod($method)) {
                self::$methodReflectionCache[$cacheKey] = false;

                return null;
            }

            return self::$methodReflectionCache[$cacheKey] = $reflection->getMethod($method);
        } catch (ReflectionException) {
            self::$methodReflectionCache[$cacheKey] = false;

            return null;
        }
    }
}
