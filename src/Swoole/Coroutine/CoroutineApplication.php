<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Foundation\Application;
use Illuminate\Container\Container;
use Swoole\Coroutine;
use Closure;

/**
 * Coroutine-aware Application Proxy
 *
 * This class acts as a proxy to the real Laravel Application instance.
 * It delegates ALL calls to the coroutine-specific sandbox application
 * when running in a coroutine, or falls back to the base application.
 *
 * CRITICAL: This class MUST override ALL public methods from Application
 * because __call() only catches undefined methods. Since we extend Application
 * but don't call parent constructor, any defined method would fail.
 */
class CoroutineApplication extends Application
{
    /**
     * The base application instance (shared across all coroutines).
     *
     * @var \Illuminate\Foundation\Application
     */
    protected $baseApp;

    /**
     * The resolution state used outside of coroutines.
     */
    protected ResolutionStack $processStack;

    /**
     * The abstracts registered as scoped() on the base application, as keys.
     *
     * @var array<string, true>
     */
    protected array $scopedAbstracts = [];

    /**
     * The number of entries in the base application's list that $scopedAbstracts reflects.
     */
    protected int $scopedAbstractsRead = 0;

    /**
     * The number of loaded providers whose resolving callbacks this proxy has copied.
     */
    protected int $providersSynced = 0;

    /**
     * Create a new coroutine application instance.
     *
     * @param  \Illuminate\Foundation\Application  $baseApp
     * @return void
     */
    public function __construct(Application $baseApp)
    {
        $this->baseApp = $baseApp;
        $this->processStack = new ResolutionStack;
        $this->syncResolvingCallbacksFrom($baseApp);

        // Laravel's own methods keep using $this->buildStack and $this->with.
        // Unset, both are served per coroutine by __get().
        unset($this->buildStack, $this->with);

        // We don't call parent constructor - this is intentional.
        // We act purely as a proxy to the current context's application.
    }

    /**
     * Copy container resolving callbacks from the real application into this proxy.
     *
     * Scoped concrete construction uses parent::make() on this proxy so nested
     * dependencies can still resolve through RequestScope. Laravel framework
     * hooks such as FormRequest validation are registered on the base
     * application during boot, so the proxy needs the same callback tables.
     */
    protected function syncResolvingCallbacksFrom(Application $app): void
    {
        $this->providersSynced = count($app->loadedProviders);
        $this->globalBeforeResolvingCallbacks = $app->globalBeforeResolvingCallbacks;
        $this->globalResolvingCallbacks = $app->globalResolvingCallbacks;
        $this->globalAfterResolvingCallbacks = $app->globalAfterResolvingCallbacks;
        $this->beforeResolvingCallbacks = $app->beforeResolvingCallbacks;
        $this->resolvingCallbacks = $app->resolvingCallbacks;
        $this->afterResolvingCallbacks = $app->afterResolvingCallbacks;
        $this->reboundCallbacks = $app->reboundCallbacks;

        if (property_exists($app, 'afterResolvingAttributeCallbacks')
            && property_exists($this, 'afterResolvingAttributeCallbacks')) {
            $this->afterResolvingAttributeCallbacks = $app->afterResolvingAttributeCallbacks;
        }

        // Laravel 13 remembers which callbacks apply to a type.
        foreach (['beforeResolvingTypes', 'callbacksForTypeCache'] as $cache) {
            if (property_exists($this, $cache)) {
                $this->{$cache} = [];
            }
        }
    }

    /**
     * Get the current application instance for the active coroutine.
     *
     * @return \Illuminate\Foundation\Application
     */
    protected function getCurrentApp()
    {
        // If we are in a coroutine, try to get the context-specific app
        $context = Coroutine::getContext();

        if ($context !== null) {
            $app = $context['octane.app'] ?? null;

            if ($app && $app !== $this) {
                return $app;
            }
        }

        // Fallback to the base application (e.g., during boot or outside coroutines)
        return $this->baseApp;
    }

    /**
     * Get the current coroutine request scope if one exists.
     */
    protected function getRequestScope(): ?RequestScope
    {
        $scope = Context::get('octane.request_scope');

        return $scope instanceof RequestScope ? $scope : null;
    }

    /**
     * Normalize an abstract using the base application's alias table.
     *
     * @param  mixed  $abstract
     * @return mixed
     */
    protected function normalizeAbstract($abstract)
    {
        if (! is_string($abstract)) {
            return $abstract;
        }

        return $this->baseApp->getAlias($abstract);
    }

    /**
     * Determine if the given abstract has a coroutine-scoped instance.
     *
     * @param  mixed  $abstract
     */
    protected function hasScopedInstance($abstract): bool
    {
        $scope = $this->getRequestScope();

        return $scope instanceof RequestScope
            && is_string($abstract = $this->normalizeAbstract($abstract))
            && $scope->has($abstract);
    }

    /**
     * Determine if the given abstract should resolve to the proxy itself.
     *
     * @param  mixed  $abstract
     */
    protected function resolvesToProxy($abstract): bool
    {
        return is_string($abstract) && $this->normalizeAbstract($abstract) === 'app';
    }

    /**
     * Get the base application (used for worker-level operations).
     *
     * @return \Illuminate\Foundation\Application
     */
    public function getBaseApplication(): Application
    {
        return $this->baseApp;
    }

    // =========================================================================
    // Container Methods
    // =========================================================================

    /**
     * Resolve the given type from the container.
     *
     * @param  string  $abstract
     * @param  array  $parameters
     * @return mixed
     */
    public function make($abstract, array $parameters = [])
    {
        $normalized = is_string($abstract) && isset($this->baseApp->aliases[$abstract])
            ? $this->baseApp->getAlias($abstract)
            : $abstract;

        if ($normalized === 'app') {
            return $this;
        }

        $context = Coroutine::getContext();
        $scope = $context !== null
            ? ($context['octane.request_scope'] ?? null)
            : Context::get('octane.request_scope');

        if ($scope instanceof RequestScope && is_string($normalized)) {
            if ($scope->has($normalized)) {
                return isset($this->scopedAbstracts[$normalized]) && $this->needsContextualBuild($normalized, $parameters)
                    ? $this->resolveScopedInstance($normalized, $scope, $parameters)
                    : $scope->get($normalized);
            }

            $resolved = $scope->resolve($normalized, $this);

            if ($resolved !== null || ($normalized === 'request' && $scope->has($normalized))) {
                return $resolved;
            }

            if ($scope->hasBinding($normalized)) {
                return $scope->resolveBinding($normalized, $this, $parameters);
            }

            $this->registerDeferredProviderOf($normalized);

            if ($this->isScopedAbstract($normalized)) {
                return $this->resolveScopedInstance($normalized, $scope, $parameters);
            }

            if ($parameters === []
                && empty($this->buildStack)
                && isset($this->baseApp->instances[$normalized])
                && ($context === null || ! isset($context['octane.app']) || $context['octane.app'] === $this)) {
                return $this->baseApp->instances[$normalized];
            }

            if ($this->shouldBuildInCoroutineScope($normalized)) {
                return $this->buildScopedConcrete($normalized, $parameters);
            }

            // A plain bind() is built anew each time, so build it here: its
            // factory then receives this proxy and sees the current request,
            // user and session instead of the worker's base application.
            if ($this->isTransientBinding($normalized)) {
                return $this->buildScopedConcrete($normalized, $parameters);
            }

            $abstract = $normalized;
        } elseif ($context !== null && is_string($normalized) && ($parent = $this->findParentScopeWith($normalized)) !== null) {
            return $parent->get($normalized);
        }

        // Honour contextual bindings while this proxy is mid-build.
        //
        // Laravel stores them per-concrete on whichever container the service
        // provider ran against — always the base app. Delegating to
        // getCurrentApp() below would resolve on that container with an empty
        // build stack, so the context is lost and an interface that is only
        // ever satisfied contextually becomes unresolvable. Interfaces reach
        // this point because shouldBuildInCoroutineScope() tests class_exists(),
        // which is false for them.
        //
        // Passport wires its controllers exactly this way, and without this
        // GET /oauth/authorize 500s with "Target
        // [Illuminate\Contracts\Auth\StatefulGuard] is not instantiable."
        if (! empty($this->buildStack) && is_string($abstract)) {
            $contextual = $this->findInContextualBindings($abstract);

            if ($contextual instanceof \Closure) {
                return $contextual($this);
            }

            if (is_string($contextual) && $contextual !== $abstract) {
                return $this->make($contextual, $parameters);
            }
        }

        if ($context !== null) {
            $contextApp = $context['octane.app'] ?? null;

            if ($contextApp && $contextApp !== $this) {
                return $contextApp->make($abstract, $parameters);
            }
        }

        return $this->baseApp->make($abstract, $parameters);
    }

    /**
     * Build a concrete on this proxy, so that its dependencies are resolved for
     * the current request.
     */
    public function buildScopedConcrete($concrete, array $parameters = [])
    {
        return $this->resolveForRequest($concrete, $parameters);
    }

    /**
     * Resolve on this proxy. Laravel's bind($abstract, Concrete::class) factories
     * call this for the concrete, which may itself be a shared binding.
     */
    protected function resolve($abstract, $parameters = [], $raiseEvents = true)
    {
        if ($parameters === [] && is_string($abstract) && $this->hasSharedInstance($this->normalizeAbstract($abstract))) {
            return $this->make($abstract);
        }

        return $this->resolveForRequest($abstract, $parameters, $raiseEvents);
    }

    /**
     * Build with Laravel's resolver, except for what must not outlive the request.
     *
     * Laravel's resolver keeps a shared object in $this->instances. This proxy serves
     * every request of the worker, so a scoped object in there would reach all of them.
     */
    protected function resolveForRequest($abstract, array $parameters = [], bool $raiseEvents = true)
    {
        // A deferred provider may have registered callbacks since the last build.
        if ($this->providersSynced !== count($this->baseApp->loadedProviders)) {
            $this->syncResolvingCallbacksFrom($this->baseApp);
        }

        $scope = $this->getRequestScope();

        // isShared() is what registers classes that carry the #[Scoped] attribute.
        if ($scope instanceof RequestScope
            && is_string($abstract)
            && $this->baseApp->isShared($abstract)
            && $this->isScopedAbstract($abstract)) {
            return $this->resolveScopedInstance($abstract, $scope, $parameters, $raiseEvents);
        }

        return parent::resolve($abstract, $parameters, $raiseEvents);
    }

    /**
     * Determine if the instance the request already has is not the one asked for.
     */
    protected function needsContextualBuild(string $abstract, array $parameters): bool
    {
        return $parameters !== []
            || (! empty($this->buildStack) && $this->getContextualConcrete($abstract) !== null);
    }

    /**
     * Find the request that started this coroutine, if it already resolved a scoped() binding.
     *
     * A coroutine that a request starts has no scope of its own. Without this it would
     * use the base application's copy, which is not the object the request works with.
     */
    protected function findParentScopeWith(string $abstract): ?RequestScope
    {
        if (! isset($this->scopedAbstracts[$abstract])) {
            return null;
        }

        for ($cid = Coroutine::getPcid(); $cid > 0; $cid = Coroutine::getPcid($cid)) {
            $scope = Coroutine::getContext($cid)['octane.request_scope'] ?? null;

            if ($scope instanceof RequestScope) {
                return $scope->has($abstract) ? $scope : null;
            }
        }

        return null;
    }

    protected function registerDeferredProviderOf(string $abstract): void
    {
        if (isset($this->baseApp->deferredServices[$abstract]) && ! isset($this->baseApp->instances[$abstract])) {
            $this->baseApp->loadDeferredProviderIfNeeded($abstract);
        }
    }

    protected function hasSharedInstance(string $abstract): bool
    {
        $scope = $this->getRequestScope();

        return $scope instanceof RequestScope
            && ($scope->has($abstract)
                || $scope->hasBinding($abstract)
                || isset($this->baseApp->instances[$abstract])
                || ($this->baseApp->bindings[$abstract]['shared'] ?? false));
    }

    /**
     * Resolve a scoped() binding of the base application once per request.
     *
     * The base application is shared by all requests of the worker. Its own copy
     * would be visible to every request in flight, and be dropped for all of them
     * as soon as any one of them ends.
     */
    protected function resolveScopedInstance(string $abstract, RequestScope $scope, array $parameters, bool $raiseEvents = true)
    {
        if ($raiseEvents) {
            $this->fireBeforeResolvingCallbacks($abstract, $parameters);
        }

        $concrete = $this->getContextualConcrete($abstract);
        $needsContextualBuild = $parameters !== [] || $concrete !== null;

        if (! $needsContextualBuild && $scope->has($abstract)) {
            return $scope->get($abstract);
        }

        $this->with[] = $parameters;

        try {
            $concrete ??= $this->getConcrete($abstract);

            $object = $this->isBuildable($concrete, $abstract)
                ? $this->build($concrete)
                : $this->make($concrete);
        } finally {
            array_pop($this->with);
        }

        foreach ($this->getExtenders($abstract) as $extender) {
            $object = $extender($object, $this);
        }

        if (! $needsContextualBuild) {
            $scope->set($abstract, $object);
        }

        if ($raiseEvents) {
            $this->fireResolvingCallbacks($abstract, $object);
        }

        return $object;
    }

    /**
     * Determine if the abstract is a scoped() binding of the base application that
     * nothing has replaced since.
     */
    protected function isScopedAbstract(string $abstract): bool
    {
        if ($this->scopedAbstractsRead !== count($this->baseApp->scopedInstances)) {
            $this->readScopedAbstracts();
        }

        return isset($this->scopedAbstracts[$abstract])
            // Replaced by a later bind().
            && ($this->baseApp->bindings[$abstract]['shared'] ?? true)
            // Replaced by instance(): the container never resolved the instance it holds.
            && (! isset($this->baseApp->instances[$abstract]) || isset($this->baseApp->resolved[$abstract]));
    }

    /**
     * Laravel appends to its list on every registration and never removes duplicates.
     */
    protected function readScopedAbstracts(): void
    {
        $names = array_filter($this->baseApp->scopedInstances, 'is_string');
        $closures = array_filter($this->baseApp->scopedInstances, fn ($entry) => $entry instanceof Closure);

        // scoped(fn (): Service => ...) lists the closure, and binds its return types to it.
        foreach ($closures === [] ? [] : $this->baseApp->bindings as $abstract => $binding) {
            if (in_array($binding['concrete'], $closures, true)) {
                $names[] = $abstract;
            }
        }

        $this->scopedAbstracts = array_fill_keys($names, true);
        $this->baseApp->scopedInstances = array_keys($this->scopedAbstracts);
        $this->scopedAbstractsRead = count($this->scopedAbstracts);
    }

    /**
     * Determine if the base application registered the abstract with bind().
     */
    protected function isTransientBinding(string $abstract): bool
    {
        return isset($this->baseApp->bindings[$abstract])
            && ! $this->baseApp->bindings[$abstract]['shared']
            && ! isset($this->baseApp->instances[$abstract]);
    }

    /**
     * Bindings and extenders always live on the base application.
     */
    protected function getConcrete($abstract)
    {
        if (is_string($abstract) && isset($this->baseApp->bindings[$abstract])) {
            return $this->baseApp->bindings[$abstract]['concrete'];
        }

        return parent::getConcrete($abstract);
    }

    protected function getExtenders($abstract)
    {
        return $this->baseApp->getExtenders($abstract);
    }

    /**
     * Laravel 13 returns early when $this->contextual is empty, which it always is on this proxy.
     */
    protected function getContextualConcrete($abstract)
    {
        foreach ([$abstract, ...($this->baseApp->abstractAliases[$abstract] ?? [])] as $name) {
            if (! is_null($binding = $this->findInContextualBindings($name))) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * Resolve a contextual binding, falling back to the base application.
     *
     * Contextual bindings — `$app->when(X)->needs(Y)->give(...)` — are stored in
     * Container::$contextual on whichever container the service provider ran
     * against, which is always the base app. When this proxy builds an unbound
     * concrete itself (see buildScopedConcrete), Laravel looks the contextual
     * binding up on *this* container, whose $contextual array is empty, so the
     * dependency falls through to a plain build.
     *
     * For an interface that is only ever satisfied contextually that is fatal.
     * Passport wires its controllers exactly this way:
     *
     *     $this->app->when([AuthorizationController::class, ...])
     *               ->needs(StatefulGuard::class)
     *               ->give(fn () => Auth::guard(config('passport.guard')));
     *
     * Without this fallback, GET /oauth/authorize 500s with
     * "Target [Illuminate\Contracts\Auth\StatefulGuard] is not instantiable."
     * Any package using contextual bindings on a controller has the same shape.
     *
     * @param  string|callable  $abstract
     * @return \Closure|string|array|null
     */
    protected function findInContextualBindings($abstract)
    {
        $binding = parent::findInContextualBindings($abstract);

        if (! is_null($binding)) {
            return $binding;
        }

        $concrete = end($this->buildStack);

        if ($concrete === false) {
            return null;
        }

        return $this->baseApp->contextual[$concrete][$abstract] ?? null;
    }

    /**
     * Determine if an abstract should be constructed by the proxy container.
     *
     * @param  string  $abstract
     * @return bool
     */
    protected function shouldBuildInCoroutineScope(string $abstract): bool
    {
        return ! $this->baseApp->bound($abstract) && class_exists($abstract);
    }

    /**
     * Determine if the given abstract type has been bound.
     *
     * @param  string  $abstract
     * @return bool
     */
    public function bound($abstract)
    {
        $normalized = is_string($abstract) && isset($this->baseApp->aliases[$abstract])
            ? $this->baseApp->getAlias($abstract)
            : $abstract;

        if ($normalized === 'app') {
            return true;
        }

        $context = Coroutine::getContext();
        $scope = $context !== null
            ? ($context['octane.request_scope'] ?? null)
            : Context::get('octane.request_scope');

        if ($scope instanceof RequestScope
            && is_string($normalized)
            && ($scope->has($normalized) || $scope->hasBinding($normalized))) {
            return true;
        }

        if ($context !== null) {
            $contextApp = $context['octane.app'] ?? null;

            if ($contextApp && $contextApp !== $this) {
                return $contextApp->bound($normalized);
            }
        }

        return $this->baseApp->bound($normalized);
    }

    /**
     * Determine if the given abstract type has been resolved.
     *
     * @param  string  $abstract
     * @return bool
     */
    public function resolved($abstract)
    {
        $normalized = is_string($abstract) && isset($this->baseApp->aliases[$abstract])
            ? $this->baseApp->getAlias($abstract)
            : $abstract;

        if ($normalized === 'app') {
            return true;
        }

        $context = Coroutine::getContext();
        $scope = $context !== null
            ? ($context['octane.request_scope'] ?? null)
            : Context::get('octane.request_scope');

        if ($scope instanceof RequestScope
            && is_string($normalized)
            && ($scope->has($normalized) || $scope->resolvedBinding($normalized))) {
            return true;
        }

        if ($context !== null) {
            $contextApp = $context['octane.app'] ?? null;

            if ($contextApp && $contextApp !== $this) {
                return $contextApp->resolved($normalized);
            }
        }

        return isset($this->resolved[$normalized]) || $this->baseApp->resolved($normalized);
    }

    /**
     * Get the container's bindings.
     *
     * @return array
     */
    public function getBindings()
    {
        return $this->getCurrentApp()->getBindings();
    }

    /**
     * Register a shared binding in the container.
     *
     * @param  string|array  $abstract
     * @param  \Closure|string|null  $concrete
     * @return void
     */
    public function singleton($abstract, $concrete = null)
    {
        if (($scope = $this->getRequestScope()) instanceof RequestScope && is_string($abstract)) {
            $scope->bind($this->normalizeAbstract($abstract), $concrete, true);

            return;
        }

        $this->getCurrentApp()->singleton($abstract, $concrete);
    }

    /**
     * Register a binding with the container.
     *
     * @param  string|array  $abstract
     * @param  \Closure|string|null  $concrete
     * @param  bool  $shared
     * @return void
     */
    public function bind($abstract, $concrete = null, $shared = false)
    {
        if (($scope = $this->getRequestScope()) instanceof RequestScope && is_string($abstract)) {
            $scope->bind($this->normalizeAbstract($abstract), $concrete, $shared);

            return;
        }

        $this->getCurrentApp()->bind($abstract, $concrete, $shared);
    }

    /**
     * Register an existing instance as shared in the container.
     *
     * @param  string  $abstract
     * @param  mixed  $instance
     * @return mixed
     */
    public function instance($abstract, $instance)
    {
        if ($this->resolvesToProxy($abstract)) {
            return $this;
        }

        $scope = $this->getRequestScope();

        if ($scope instanceof RequestScope && is_string($abstract = $this->normalizeAbstract($abstract))) {
            $scope->set($abstract, $instance);

            $this->rebound($abstract);

            return $instance;
        }

        return $this->getCurrentApp()->instance($abstract, $instance);
    }

    /**
     * Call the given Closure / class@method and inject its dependencies.
     *
     * @param  callable|string  $callback
     * @param  array<string, mixed>  $parameters
     * @param  string|null  $defaultMethod
     * @return mixed
     */
    public function call($callback, array $parameters = [], $defaultMethod = null)
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            return parent::call($callback, $parameters, $defaultMethod);
        }

        return $this->getCurrentApp()->call($callback, $parameters, $defaultMethod);
    }

    /**
     * Alias a type to a different name.
     *
     * @param  string  $abstract
     * @param  string  $alias
     * @return void
     */
    public function alias($abstract, $alias)
    {
        $this->getCurrentApp()->alias($abstract, $alias);
    }

    /**
     * Assign a set of tags to a given binding.
     *
     * @param  array|string  $abstracts
     * @param  array|mixed  ...$tags
     * @return void
     */
    public function tag($abstracts, $tags)
    {
        $this->getCurrentApp()->tag($abstracts, $tags);
    }

    /**
     * Resolve all of the bindings for a given tag.
     *
     * @param  string  $tag
     * @return iterable
     */
    public function tagged($tag)
    {
        return $this->getCurrentApp()->tagged($tag);
    }

    /**
     * Register a binding if it hasn't already been registered.
     *
     * @param  string  $abstract
     * @param  \Closure|string|null  $concrete
     * @param  bool  $shared
     * @return void
     */
    public function bindIf($abstract, $concrete = null, $shared = false)
    {
        if ($this->getRequestScope() instanceof RequestScope && is_string($abstract)) {
            if (! $this->bound($abstract)) {
                $this->bind($abstract, $concrete, $shared);
            }

            return;
        }

        if (! $this->bound($abstract)) {
            $this->bind($abstract, $concrete, $shared);

            return;
        }

        $this->getCurrentApp()->bindIf($abstract, $concrete, $shared);
    }

    /**
     * Register a shared binding if it hasn't already been registered.
     *
     * @param  string  $abstract
     * @param  \Closure|string|null  $concrete
     * @return void
     */
    public function singletonIf($abstract, $concrete = null)
    {
        if ($this->getRequestScope() instanceof RequestScope && is_string($abstract)) {
            if (! $this->bound($abstract)) {
                $this->singleton($abstract, $concrete);
            }

            return;
        }

        if (! $this->bound($abstract)) {
            $this->singleton($abstract, $concrete);

            return;
        }

        $this->getCurrentApp()->singletonIf($abstract, $concrete);
    }

    /**
     * Register a scoped binding in the container.
     *
     * @param  string  $abstract
     * @param  \Closure|string|null  $concrete
     * @return void
     */
    public function scoped($abstract, $concrete = null)
    {
        if (($scope = $this->getRequestScope()) instanceof RequestScope && is_string($abstract)) {
            $scope->bind($this->normalizeAbstract($abstract), $concrete, true);

            return;
        }

        $this->getCurrentApp()->scoped($abstract, $concrete);
    }

    /**
     * Register a scoped binding if it hasn't already been registered.
     *
     * @param  string  $abstract
     * @param  \Closure|string|null  $concrete
     * @return void
     */
    public function scopedIf($abstract, $concrete = null)
    {
        if ($this->getRequestScope() instanceof RequestScope && is_string($abstract)) {
            if (! $this->bound($abstract)) {
                $this->scoped($abstract, $concrete);
            }

            return;
        }

        if (! $this->bound($abstract)) {
            $this->scoped($abstract, $concrete);

            return;
        }

        $this->getCurrentApp()->scopedIf($abstract, $concrete);
    }

    /**
     * "Extend" an abstract type in the container.
     *
     * @param  string  $abstract
     * @param  \Closure  $closure
     * @return void
     */
    public function extend($abstract, Closure $closure)
    {
        $this->getCurrentApp()->extend($abstract, $closure);
    }

    /**
     * Register a new before resolving callback.
     *
     * @param  \Closure|string  $abstract
     * @param  \Closure|null  $callback
     * @return void
     */
    public function beforeResolving($abstract, ?Closure $callback = null)
    {
        parent::beforeResolving($abstract, $callback);

        $this->getCurrentApp()->beforeResolving($abstract, $callback);
    }

    /**
     * Register a new resolving callback.
     *
     * @param  \Closure|string  $abstract
     * @param  \Closure|null  $callback
     * @return void
     */
    public function resolving($abstract, ?Closure $callback = null)
    {
        parent::resolving($abstract, $callback);

        $this->getCurrentApp()->resolving($abstract, $callback);
    }

    /**
     * Register a new after resolving callback.
     *
     * @param  \Closure|string  $abstract
     * @param  \Closure|null  $callback
     * @return void
     */
    public function afterResolving($abstract, ?Closure $callback = null)
    {
        parent::afterResolving($abstract, $callback);

        $this->getCurrentApp()->afterResolving($abstract, $callback);
    }

    /**
     * Get the alias for an abstract if available.
     *
     * @param  string  $abstract
     * @return string
     */
    public function getAlias($abstract)
    {
        return $this->getCurrentApp()->getAlias($abstract);
    }

    /**
     * Remove all of the extender callbacks for a given type.
     *
     * @param  string  $abstract
     * @return void
     */
    public function forgetExtenders($abstract)
    {
        $this->getCurrentApp()->forgetExtenders($abstract);
    }

    /**
     * Remove a resolved instance from the instance cache.
     *
     * @param  string  $abstract
     * @return void
     */
    public function forgetInstance($abstract)
    {
        if ($this->resolvesToProxy($abstract)) {
            return;
        }

        $scope = $this->getRequestScope();

        if ($scope instanceof RequestScope && is_string($abstract = $this->normalizeAbstract($abstract))) {
            $scope->forget($abstract);

            return;
        }

        $this->getCurrentApp()->forgetInstance($abstract);
    }

    /**
     * Clear all of the instances from the container.
     *
     * @return void
     */
    public function forgetInstances()
    {
        if (($scope = $this->getRequestScope()) instanceof RequestScope) {
            $scope->clear();

            return;
        }

        $this->getCurrentApp()->forgetInstances();
    }

    /**
     * Clear all of the scoped instances from the container.
     *
     * @return void
     */
    public function forgetScopedInstances()
    {
        if (($scope = $this->getRequestScope()) instanceof RequestScope) {
            foreach (array_filter($this->baseApp->scopedInstances, 'is_string') as $abstract) {
                $scope->forget($abstract);
            }

            return;
        }

        $this->getCurrentApp()->forgetScopedInstances();
    }

    /**
     * Flush the container of all bindings and resolved instances.
     *
     * @return void
     */
    public function flush()
    {
        if (($scope = $this->getRequestScope()) instanceof RequestScope) {
            $scope->clear();

            return;
        }

        $this->getCurrentApp()->flush();
    }

    // =========================================================================
    // ArrayAccess Implementation
    // =========================================================================

    /**
     * Get the value at a given offset.
     *
     * @param  string  $key
     * @return mixed
     */
    public function offsetGet($key): mixed
    {
        return $this->make($key);
    }

    /**
     * Set the value at a given offset.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    public function offsetSet($key, $value): void
    {
        if ($this->getRequestScope() instanceof RequestScope && ! $value instanceof Closure) {
            $this->instance($key, $value);

            return;
        }

        $this->getCurrentApp()->offsetSet($key, $value);
    }

    /**
     * Determine if a given offset exists.
     *
     * @param  string  $key
     * @return bool
     */
    public function offsetExists($key): bool
    {
        return $this->bound($key);
    }

    /**
     * Unset the value at a given offset.
     *
     * @param  string  $key
     * @return void
     */
    public function offsetUnset($key): void
    {
        $this->forgetInstance($key);
    }

    // =========================================================================
    // Path Methods
    // =========================================================================

    /**
     * Get the base path of the Laravel installation.
     *
     * @param  string  $path
     * @return string
     */
    public function basePath($path = '')
    {
        return $this->getCurrentApp()->basePath($path);
    }

    /**
     * Get the path to the bootstrap directory.
     *
     * @param  string  $path
     * @return string
     */
    public function bootstrapPath($path = '')
    {
        return $this->getCurrentApp()->bootstrapPath($path);
    }

    /**
     * Get the path to the application configuration files.
     *
     * @param  string  $path
     * @return string
     */
    public function configPath($path = '')
    {
        return $this->getCurrentApp()->configPath($path);
    }

    /**
     * Get the path to the database directory.
     *
     * @param  string  $path
     * @return string
     */
    public function databasePath($path = '')
    {
        return $this->getCurrentApp()->databasePath($path);
    }

    /**
     * Get the path to the language files.
     *
     * @param  string  $path
     * @return string
     */
    public function langPath($path = '')
    {
        return $this->getCurrentApp()->langPath($path);
    }

    /**
     * Get the path to the public / web directory.
     *
     * @param  string  $path
     * @return string
     */
    public function publicPath($path = '')
    {
        return $this->getCurrentApp()->publicPath($path);
    }

    /**
     * Get the path to the storage directory.
     *
     * @param  string  $path
     * @return string
     */
    public function storagePath($path = '')
    {
        return $this->getCurrentApp()->storagePath($path);
    }

    /**
     * Get the path to the resources directory.
     *
     * @param  string  $path
     * @return string
     */
    public function resourcePath($path = '')
    {
        return $this->getCurrentApp()->resourcePath($path);
    }

    /**
     * Get the path to the application "app" directory.
     *
     * @param  string  $path
     * @return string
     */
    public function path($path = '')
    {
        return $this->getCurrentApp()->path($path);
    }

    /**
     * Get the path to the views directory.
     *
     * @param  string  $path
     * @return string
     */
    public function viewPath($path = '')
    {
        return $this->getCurrentApp()->viewPath($path);
    }

    /**
     * Join the given paths together.
     *
     * @param  string  $basePath
     * @param  string  $path
     * @return string
     */
    public function joinPaths($basePath, $path = '')
    {
        return $this->getCurrentApp()->joinPaths($basePath, $path);
    }

    // =========================================================================
    // Environment Methods
    // =========================================================================

    /**
     * Get or check the current application environment.
     *
     * @param  string|array  ...$environments
     * @return string|bool
     */
    public function environment(...$environments)
    {
        return $this->getCurrentApp()->environment(...$environments);
    }

    /**
     * Determine if the application is in the local environment.
     *
     * @return bool
     */
    public function isLocal()
    {
        return $this->getCurrentApp()->isLocal();
    }

    /**
     * Determine if the application is in the production environment.
     *
     * @return bool
     */
    public function isProduction()
    {
        return $this->getCurrentApp()->isProduction();
    }

    /**
     * Detect the application's current environment.
     *
     * @param  \Closure  $callback
     * @return string
     */
    public function detectEnvironment(Closure $callback)
    {
        return $this->getCurrentApp()->detectEnvironment($callback);
    }

    /**
     * Determine if the application is running in the console.
     *
     * @return bool
     */
    public function runningInConsole()
    {
        return $this->getCurrentApp()->runningInConsole();
    }

    /**
     * Determine if the application is running unit tests.
     *
     * @return bool
     */
    public function runningUnitTests()
    {
        return $this->getCurrentApp()->runningUnitTests();
    }

    /**
     * Determine if the application has been bootstrapped before.
     *
     * @return bool
     */
    public function hasBeenBootstrapped()
    {
        return $this->getCurrentApp()->hasBeenBootstrapped();
    }

    // =========================================================================
    // Service Provider Methods
    // =========================================================================

    /**
     * Register a service provider with the application.
     *
     * @param  \Illuminate\Support\ServiceProvider|string  $provider
     * @param  bool  $force
     * @return \Illuminate\Support\ServiceProvider
     */
    public function register($provider, $force = false)
    {
        return $this->getCurrentApp()->register($provider, $force);
    }

    /**
     * Get the registered service provider instance if it exists.
     *
     * @param  \Illuminate\Support\ServiceProvider|string  $provider
     * @return \Illuminate\Support\ServiceProvider|null
     */
    public function getProvider($provider)
    {
        return $this->getCurrentApp()->getProvider($provider);
    }

    /**
     * Get the registered service provider instances if any exist.
     *
     * @param  \Illuminate\Support\ServiceProvider|string  $provider
     * @return array
     */
    public function getProviders($provider)
    {
        return $this->getCurrentApp()->getProviders($provider);
    }

    /**
     * Resolve a service provider instance from the class name.
     *
     * @param  string  $provider
     * @return \Illuminate\Support\ServiceProvider
     */
    public function resolveProvider($provider)
    {
        return $this->getCurrentApp()->resolveProvider($provider);
    }

    /**
     * Load and boot all of the remaining deferred providers.
     *
     * @return void
     */
    public function loadDeferredProviders()
    {
        $this->getCurrentApp()->loadDeferredProviders();
    }

    /**
     * Load the provider for a deferred service.
     *
     * @param  string  $service
     * @return void
     */
    public function loadDeferredProvider($service)
    {
        $this->getCurrentApp()->loadDeferredProvider($service);
    }

    /**
     * Register a deferred provider and service.
     *
     * @param  string  $provider
     * @param  string|null  $service
     * @return void
     */
    public function registerDeferredProvider($provider, $service = null)
    {
        $this->getCurrentApp()->registerDeferredProvider($provider, $service);
    }

    /**
     * Boot the application's service providers.
     *
     * @return void
     */
    public function boot()
    {
        $this->getCurrentApp()->boot();
    }

    /**
     * Register a new boot listener.
     *
     * @param  callable  $callback
     * @return void
     */
    public function booting($callback)
    {
        $this->getCurrentApp()->booting($callback);
    }

    /**
     * Register a new "booted" listener.
     *
     * @param  callable  $callback
     * @return void
     */
    public function booted($callback)
    {
        $this->getCurrentApp()->booted($callback);
    }

    /**
     * Determine if the application has booted.
     *
     * @return bool
     */
    public function isBooted()
    {
        return $this->getCurrentApp()->isBooted();
    }

    /**
     * Get the service providers that have been loaded.
     *
     * @return array
     */
    public function getLoadedProviders()
    {
        return $this->getCurrentApp()->getLoadedProviders();
    }

    /**
     * Determine if the given service provider is loaded.
     *
     * @param  string  $provider
     * @return bool
     */
    public function providerIsLoaded(string $provider)
    {
        return $this->getCurrentApp()->providerIsLoaded($provider);
    }

    /**
     * Get the application's deferred services.
     *
     * @return array
     */
    public function getDeferredServices()
    {
        return $this->getCurrentApp()->getDeferredServices();
    }

    /**
     * Set the application's deferred services.
     *
     * @param  array  $services
     * @return void
     */
    public function setDeferredServices(array $services)
    {
        $this->getCurrentApp()->setDeferredServices($services);
    }

    /**
     * Add an array of services to the application's deferred services.
     *
     * @param  array  $services
     * @return void
     */
    public function addDeferredServices(array $services)
    {
        $this->getCurrentApp()->addDeferredServices($services);
    }

    /**
     * Determine if the given service is a deferred service.
     *
     * @param  string  $service
     * @return bool
     */
    public function isDeferredService($service)
    {
        return $this->getCurrentApp()->isDeferredService($service);
    }

    // =========================================================================
    // Bootstrapping Methods
    // =========================================================================

    /**
     * Run the given array of bootstrap classes.
     *
     * @param  string[]  $bootstrappers
     * @return void
     */
    public function bootstrapWith(array $bootstrappers)
    {
        $this->getCurrentApp()->bootstrapWith($bootstrappers);
    }

    // =========================================================================
    // Locale Methods
    // =========================================================================

    /**
     * Get the current application locale.
     *
     * @return string
     */
    public function getLocale()
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            return $this->make('config')->get('app.locale');
        }

        return $this->getCurrentApp()->getLocale();
    }

    /**
     * Get the current application locale.
     *
     * @return string
     */
    public function currentLocale()
    {
        return $this->getLocale();
    }

    /**
     * Get the current application fallback locale.
     *
     * @return string
     */
    public function getFallbackLocale()
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            return $this->make('config')->get('app.fallback_locale');
        }

        return $this->getCurrentApp()->getFallbackLocale();
    }

    /**
     * Set the current application locale.
     *
     * @param  string  $locale
     * @return void
     */
    public function setLocale($locale)
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            $config = $this->make('config');
            $previous = $config->get('app.locale');

            $config->set('app.locale', $locale);
            $this->make('translator')->setLocale($locale);

            if ($this->bound('events')) {
                $this->make('events')->dispatch(new \Illuminate\Foundation\Events\LocaleUpdated($locale, $previous));
            }

            return;
        }

        $this->getCurrentApp()->setLocale($locale);
    }

    /**
     * Set the current application fallback locale.
     *
     * @param  string  $fallbackLocale
     * @return void
     */
    public function setFallbackLocale($fallbackLocale)
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            $this->make('config')->set('app.fallback_locale', $fallbackLocale);
            $this->make('translator')->setFallback($fallbackLocale);

            return;
        }

        $this->getCurrentApp()->setFallbackLocale($fallbackLocale);
    }

    /**
     * Determine if the application locale is the given locale.
     *
     * @param  string  $locale
     * @return bool
     */
    public function isLocale($locale)
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            return $this->getLocale() === $locale;
        }

        return $this->getCurrentApp()->isLocale($locale);
    }

    // =========================================================================
    // Misc Application Methods
    // =========================================================================

    /**
     * Get the version number of the application.
     *
     * @return string
     */
    public function version()
    {
        return $this->getCurrentApp()->version();
    }

    /**
     * Register a terminating callback with the application.
     *
     * @param  callable|string  $callback
     * @return $this
     */
    /**
     * Register a terminating callback.
     *
     * A callback registered during a request belongs to that request. Forwarded to the
     * base application it ran at the end of every later request and was never removed:
     * the Blade engine, which Octane resolves again on every request, registers one each
     * time, so a worker ran and kept one more callback per request it had served.
     *
     * @param  callable|string  $callback
     * @return $this
     */
    public function terminating($callback)
    {
        $scope = $this->getRequestScope();

        if ($scope instanceof RequestScope) {
            $scope->addTerminatingCallback($callback);

            return $this;
        }

        $this->getCurrentApp()->terminating($callback);

        return $this;
    }

    /**
     * Terminate the application.
     *
     * Runs the callbacks registered at boot, then the ones this request registered.
     *
     * @return void
     */
    public function terminate()
    {
        try {
            $this->getCurrentApp()->terminate();
        } finally {
            ComponentViewFactory::set();
        }

        $scope = $this->getRequestScope();

        if ($scope instanceof RequestScope) {
            // A callback may register another one; it runs in the same pass.
            for ($index = 0; ($callback = $scope->terminatingCallback($index)) !== null; $index++) {
                $this->call($callback);
            }
        }
    }

    /**
     * Register the core class aliases in the container.
     *
     * @return void
     */
    public function registerCoreContainerAliases()
    {
        $this->getCurrentApp()->registerCoreContainerAliases();
    }

    /**
     * Get the application namespace.
     *
     * @return string
     */
    public function getNamespace()
    {
        return $this->getCurrentApp()->getNamespace();
    }

    /**
     * Throw an HttpException with the given data.
     *
     * @param  int  $code
     * @param  string  $message
     * @param  array  $headers
     * @return never
     */
    public function abort($code, $message = '', array $headers = [])
    {
        $this->getCurrentApp()->abort($code, $message, $headers);
    }

    /**
     * Determine if middleware has been disabled for the application.
     *
     * @return bool
     */
    public function shouldSkipMiddleware()
    {
        return $this->getCurrentApp()->shouldSkipMiddleware();
    }

    /**
     * Get the path to the cached services.php file.
     *
     * @return string
     */
    public function getCachedServicesPath()
    {
        return $this->getCurrentApp()->getCachedServicesPath();
    }

    /**
     * Get the path to the cached packages.php file.
     *
     * @return string
     */
    public function getCachedPackagesPath()
    {
        return $this->getCurrentApp()->getCachedPackagesPath();
    }

    /**
     * Determine if the application configuration is cached.
     *
     * @return bool
     */
    public function configurationIsCached()
    {
        return $this->getCurrentApp()->configurationIsCached();
    }

    /**
     * Get the path to the configuration cache file.
     *
     * @return string
     */
    public function getCachedConfigPath()
    {
        return $this->getCurrentApp()->getCachedConfigPath();
    }

    /**
     * Determine if the application routes are cached.
     *
     * @return bool
     */
    public function routesAreCached()
    {
        return $this->getCurrentApp()->routesAreCached();
    }

    /**
     * Get the path to the routes cache file.
     *
     * @return string
     */
    public function getCachedRoutesPath()
    {
        return $this->getCurrentApp()->getCachedRoutesPath();
    }

    /**
     * Determine if the application events are cached.
     *
     * @return bool
     */
    public function eventsAreCached()
    {
        return $this->getCurrentApp()->eventsAreCached();
    }

    /**
     * Get the path to the events cache file.
     *
     * @return string
     */
    public function getCachedEventsPath()
    {
        return $this->getCurrentApp()->getCachedEventsPath();
    }

    /**
     * Determine if the framework's base configuration should be merged.
     *
     * @return bool
     */
    public function shouldMergeFrameworkConfiguration()
    {
        return $this->getCurrentApp()->shouldMergeFrameworkConfiguration();
    }

    /**
     * Indicate that the framework's base configuration should not be merged.
     *
     * @return $this
     */
    public function dontMergeFrameworkConfiguration()
    {
        $this->getCurrentApp()->dontMergeFrameworkConfiguration();
        return $this;
    }

    // =========================================================================
    // Maintenance Mode Methods
    // =========================================================================

    /**
     * Determine if the application is currently down for maintenance.
     *
     * @return bool
     */
    public function isDownForMaintenance()
    {
        return $this->getCurrentApp()->isDownForMaintenance();
    }

    /**
     * Get the path to the maintenance file.
     *
     * @return string
     */
    public function maintenanceMode()
    {
        return $this->getCurrentApp()->maintenanceMode();
    }

    // =========================================================================
    // Additional Application / Container Methods
    // =========================================================================

    public function addAbsoluteCachePathPrefix($prefix)
    {
        return $this->getCurrentApp()->addAbsoluteCachePathPrefix($prefix);
    }

    public function addContextualBinding($concrete, $abstract, $implementation)
    {
        return $this->getCurrentApp()->addContextualBinding($concrete, $abstract, $implementation);
    }

    public function afterBootstrapping($bootstrapper, \Closure $callback)
    {
        return $this->getCurrentApp()->afterBootstrapping($bootstrapper, $callback);
    }

    public function afterLoadingEnvironment(\Closure $callback)
    {
        return $this->getCurrentApp()->afterLoadingEnvironment($callback);
    }

    public function afterResolvingAttribute(string $attribute, \Closure $callback)
    {
        if (method_exists(Application::class, 'afterResolvingAttribute')) {
            parent::afterResolvingAttribute($attribute, $callback);
        }

        $app = $this->getCurrentApp();

        if (method_exists($app, 'afterResolvingAttribute')) {
            return $app->afterResolvingAttribute($attribute, $callback);
        }

        return null;
    }

    public function beforeBootstrapping($bootstrapper, \Closure $callback)
    {
        return $this->getCurrentApp()->beforeBootstrapping($bootstrapper, $callback);
    }

    public function bindMethod($method, $callback)
    {
        return $this->getCurrentApp()->bindMethod($method, $callback);
    }

    public function build($concrete)
    {
        if ($this->getRequestScope() instanceof RequestScope) {
            return parent::build($concrete);
        }

        return $this->getCurrentApp()->build($concrete);
    }

    public function callMethodBinding($method, $instance)
    {
        return $this->getCurrentApp()->callMethodBinding($method, $instance);
    }

    public static function configure(?string $basePath = null)
    {
        return parent::configure($basePath);
    }

    public function currentEnvironmentIs($environments)
    {
        return $this->getCurrentApp()->currentEnvironmentIs($environments);
    }

    public function currentlyResolving()
    {
        $stack = $this->buildStack;

        return end($stack) ?: $this->getCurrentApp()->currentlyResolving();
    }

    public function environmentFile()
    {
        return $this->getCurrentApp()->environmentFile();
    }

    public function environmentFilePath()
    {
        return $this->getCurrentApp()->environmentFilePath();
    }

    public function environmentPath()
    {
        return $this->getCurrentApp()->environmentPath();
    }

    public function factory($abstract)
    {
        return $this->getCurrentApp()->factory($abstract);
    }

    public function fireAfterResolvingAttributeCallbacks(array $attributes, $object)
    {
        return $this->getCurrentApp()->fireAfterResolvingAttributeCallbacks($attributes, $object);
    }

    public static function flushMacros()
    {
        return parent::flushMacros();
    }

    public function get(string $id)
    {
        return $this->make($id);
    }

    public function getBootstrapProvidersPath()
    {
        return $this->getCurrentApp()->getBootstrapProvidersPath();
    }

    public static function getInstance()
    {
        return parent::getInstance();
    }

    public function handle(\Symfony\Component\HttpFoundation\Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
    {
        $scope = $this->getRequestScope();

        if (! $scope instanceof RequestScope) {
            return $this->getCurrentApp()->handle($request, $type, $catch);
        }

        if (! $request instanceof \Illuminate\Http\Request) {
            $request = \Illuminate\Http\Request::createFromBase($request);
        }

        $keys = [
            'request',
            \Illuminate\Http\Request::class,
            \Symfony\Component\HttpFoundation\Request::class,
        ];
        $previous = [];

        foreach ($keys as $key) {
            $previous[$key] = [
                'exists' => $scope->has($key),
                'value' => $scope->get($key),
            ];

            $scope->set($key, $request);
        }

        try {
            return $this->make(\Illuminate\Contracts\Http\Kernel::class)->handle($request);
        } finally {
            foreach ($previous as $key => $state) {
                if ($state['exists']) {
                    $scope->set($key, $state['value']);
                } else {
                    $scope->forget($key);
                }
            }
        }
    }

    public function handleCommand(\Symfony\Component\Console\Input\InputInterface $input)
    {
        return $this->getCurrentApp()->handleCommand($input);
    }

    public function handleRequest(\Illuminate\Http\Request $request)
    {
        return $this->getCurrentApp()->handleRequest($request);
    }

    public function has(string $id): bool
    {
        return $this->bound($id);
    }

    public function hasDebugModeEnabled()
    {
        return $this->getCurrentApp()->hasDebugModeEnabled();
    }

    public static function hasMacro($name)
    {
        return parent::hasMacro($name);
    }

    public function hasMethodBinding($method)
    {
        return $this->getCurrentApp()->hasMethodBinding($method);
    }

    public static function inferBasePath()
    {
        return parent::inferBasePath();
    }

    public function isAlias($name)
    {
        return $this->getCurrentApp()->isAlias($name);
    }

    public function isShared($abstract)
    {
        if ($this->resolvesToProxy($abstract) || $this->hasScopedInstance($abstract)) {
            return true;
        }

        return $this->getCurrentApp()->isShared($abstract);
    }

    public function loadEnvironmentFrom($file)
    {
        return $this->getCurrentApp()->loadEnvironmentFrom($file);
    }

    public static function macro($name, $macro)
    {
        return parent::macro($name, $macro);
    }

    public function makeWith($abstract, array $parameters = [])
    {
        return $this->make($abstract, $parameters);
    }

    public static function mixin($mixin, $replace = true)
    {
        return parent::mixin($mixin, $replace);
    }

    public function provideFacades($namespace)
    {
        return $this->getCurrentApp()->provideFacades($namespace);
    }

    /**
     * Register a rebinding callback.
     *
     * A rebinding of a request-scoped abstract belongs to the request. Laravel's
     * AuthManager calls refresh('request', $guard, 'setRequest') for every guard
     * it creates, and the auth manager is request-scoped, so delegating to the
     * base application kept one callback (and the guard, request, session and
     * user it captures) per request for the life of the worker. It also handed
     * the guard the base application's request instead of the current one.
     *
     * @param  string  $abstract
     * @param  \Closure  $callback
     * @return mixed
     */
    public function rebinding($abstract, \Closure $callback)
    {
        $scope = $this->getRequestScope();

        if ($scope instanceof RequestScope
            && is_string($key = $this->normalizeAbstract($abstract))
            && $scope->has($key)) {
            $scope->addReboundCallback($key, $callback);

            return $this->make($key);
        }

        return $this->getCurrentApp()->rebinding($abstract, $callback);
    }

    public function refresh($abstract, $target, $method)
    {
        return $this->rebinding($abstract, function ($app, $instance) use ($target, $method) {
            $target->{$method}($instance);
        });
    }

    /**
     * Fire the "rebound" callbacks for the given abstract type.
     *
     * Request-local callbacks run first, then any registered on this proxy.
     *
     * @param  string  $abstract
     * @return void
     */
    protected function rebound($abstract)
    {
        $scope = $this->getRequestScope();

        if ($scope instanceof RequestScope && is_string($key = $this->normalizeAbstract($abstract))) {
            $callbacks = $scope->reboundCallbacks($key);

            if ($callbacks !== []) {
                $instance = $this->make($key);

                foreach ($callbacks as $callback) {
                    $callback($this, $instance);
                }
            }
        }

        parent::rebound($abstract);
    }

    public function registerConfiguredProviders()
    {
        return $this->getCurrentApp()->registerConfiguredProviders();
    }

    public function registered($callback)
    {
        return $this->getCurrentApp()->registered($callback);
    }

    public function removeDeferredServices(array $services)
    {
        return $this->getCurrentApp()->removeDeferredServices($services);
    }

    public function resolveEnvironmentUsing(?callable $callback)
    {
        return $this->getCurrentApp()->resolveEnvironmentUsing($callback);
    }

    public function resolveFromAttribute(\ReflectionAttribute $attribute, ?\ReflectionParameter $parameter = null)
    {
        $app = $this->getCurrentApp();

        // Laravel 13 passes the resolving parameter to contextual attribute
        // handlers, while Laravel 11 and 12 only pass the attribute itself.
        return $parameter === null
            ? $app->resolveFromAttribute($attribute)
            : $app->resolveFromAttribute($attribute, $parameter);
    }

    public function runningConsoleCommand(...$commands)
    {
        return $this->getCurrentApp()->runningConsoleCommand(...$commands);
    }

    public function setBasePath($basePath)
    {
        return $this->getCurrentApp()->setBasePath($basePath);
    }

    public static function setInstance(?\Illuminate\Contracts\Container\Container $container = null)
    {
        return parent::setInstance($container);
    }

    public function useAppPath($path)
    {
        return $this->getCurrentApp()->useAppPath($path);
    }

    public function useBootstrapPath($path)
    {
        return $this->getCurrentApp()->useBootstrapPath($path);
    }

    public function useConfigPath($path)
    {
        return $this->getCurrentApp()->useConfigPath($path);
    }

    public function useDatabasePath($path)
    {
        return $this->getCurrentApp()->useDatabasePath($path);
    }

    public function useEnvironmentPath($path)
    {
        return $this->getCurrentApp()->useEnvironmentPath($path);
    }

    public function useLangPath($path)
    {
        return $this->getCurrentApp()->useLangPath($path);
    }

    public function usePublicPath($path)
    {
        return $this->getCurrentApp()->usePublicPath($path);
    }

    public function useStoragePath($path)
    {
        return $this->getCurrentApp()->useStoragePath($path);
    }

    public function when($concrete)
    {
        return $this->getCurrentApp()->when($concrete);
    }

    public function whenHasAttribute(string $attribute, \Closure $handler)
    {
        return $this->getCurrentApp()->whenHasAttribute($attribute, $handler);
    }

    public function wrap(\Closure $callback, array $parameters = [])
    {
        return $this->getCurrentApp()->wrap($callback, $parameters);
    }

    // =========================================================================
    // Magic Methods
    // =========================================================================

    /**
     * Dynamically access application services.
     *
     * @param  string  $key
     * @return mixed
     */
    public function &__get($key)
    {
        if ($key === 'buildStack' || $key === 'with') {
            return $this->resolutionStack()->{$key};
        }

        $value = $this->getCurrentApp()->$key;

        return $value;
    }

    /**
     * Without this, empty($this->buildStack) is true whatever the stack holds.
     */
    public function __isset($key)
    {
        return $key === 'buildStack' || $key === 'with';
    }

    protected function resolutionStack(): ResolutionStack
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            return $this->processStack;
        }

        return $context[ResolutionStack::CONTEXT_KEY] ??= new ResolutionStack;
    }

    /**
     * Dynamically set application services.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    public function __set($key, $value)
    {
        $this->getCurrentApp()->$key = $value;
    }

    /**
     * Dynamically handle calls to the application.
     * This catches any method not explicitly overridden above.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return $this->getCurrentApp()->$method(...$parameters);
    }

    /**
     * Handle static method calls.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return mixed
     */
    public static function __callStatic($method, $parameters)
    {
        return Container::getInstance()->$method(...$parameters);
    }
}
