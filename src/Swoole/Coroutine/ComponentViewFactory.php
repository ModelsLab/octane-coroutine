<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Traits\ForwardsCalls;
use Illuminate\View\Component;
use ReflectionProperty;

/**
 * The view factory Blade component classes use in a worker.
 *
 * Illuminate\View\Component keeps the factory it first resolved in a static
 * property. In a worker that is the factory of one request, with the data shared
 * in that request, and Component::view() of every other open request used it too.
 * This object takes its place and asks for the current request's factory on each
 * call.
 */
class ComponentViewFactory implements Factory
{
    use ForwardsCalls;

    /**
     * Use this factory in the worker. The framework empties the static property
     * each time a request ends, so it is set again right after, and also when a
     * request creates its own view factory: the framework's callback can run last.
     */
    public static function install(Application $app): void
    {
        self::set();

        $app->terminating(static function (): void {
            self::set();
        });
    }

    public static function set(): void
    {
        static $property = null;

        if ($property === null) {
            $property = property_exists(Component::class, 'factory')
                ? new ReflectionProperty(Component::class, 'factory')
                : false;
        }

        if ($property !== false && ! $property->getValue() instanceof self) {
            $property->setValue(null, new self);
        }
    }

    public function exists($view)
    {
        return $this->current()->exists($view);
    }

    public function file($path, $data = [], $mergeData = [])
    {
        return $this->current()->file($path, $data, $mergeData);
    }

    public function make($view, $data = [], $mergeData = [])
    {
        return $this->current()->make($view, $data, $mergeData);
    }

    public function share($key, $value = null)
    {
        return $this->current()->share($key, $value);
    }

    public function composer($views, $callback)
    {
        return $this->current()->composer($views, $callback);
    }

    public function creator($views, $callback)
    {
        return $this->current()->creator($views, $callback);
    }

    public function addNamespace($namespace, $hints)
    {
        $this->current()->addNamespace($namespace, $hints);

        return $this;
    }

    public function replaceNamespace($namespace, $hints)
    {
        $this->current()->replaceNamespace($namespace, $hints);

        return $this;
    }

    public function __call($method, $parameters)
    {
        return $this->forwardCallTo($this->current(), $method, $parameters);
    }

    private function current(): Factory
    {
        return Container::getInstance()->make('view');
    }
}
