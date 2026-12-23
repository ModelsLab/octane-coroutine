<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Foundation\Http\Kernel;

/**
 * Laravel's own HTTP kernel without the wasted half of middleware termination.
 *
 * After every response Laravel builds each middleware of the request a second
 * time, dependencies included, only to ask whether it has a terminate() method.
 * Almost none do. The class answers that without an instance.
 */
class HttpKernel extends Kernel
{
    /**
     * @var array<string, bool>
     */
    protected static array $terminable = [];

    /**
     * Take over the state of a booted stock kernel.
     */
    public static function fromKernel(Kernel $kernel): self
    {
        $instance = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();

        foreach (get_object_vars($kernel) as $property => $value) {
            $instance->{$property} = $value;
        }

        return $instance;
    }

    protected function terminateMiddleware($request, $response)
    {
        $middlewares = $this->app->shouldSkipMiddleware() ? [] : array_merge(
            $this->gatherRouteMiddleware($request),
            $this->middleware
        );

        foreach ($middlewares as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            [$name] = $this->parseMiddleware($middleware);

            if (! $this->mayBeTerminable($name)) {
                continue;
            }

            $instance = $this->app->make($name);

            if (method_exists($instance, 'terminate')) {
                $instance->terminate($request, $response);
            }
        }
    }

    /**
     * A bound name can resolve to any class, so only an unbound class name
     * settles the question without building it.
     */
    protected function mayBeTerminable(string $name): bool
    {
        if (isset(self::$terminable[$name])) {
            return self::$terminable[$name];
        }

        $terminable = $this->app->bound($name)
            || ! class_exists($name)
            || method_exists($name, 'terminate');

        return self::$terminable[$name] = $terminable;
    }
}
