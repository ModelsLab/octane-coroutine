<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Traits\ForwardsCalls;
use Swoole\Coroutine;

/**
 * The event dispatcher Eloquent uses in a worker.
 *
 * Model::withoutEvents() (saveQuietly(), deleteQuietly(), ...) swaps the static
 * Model::$dispatcher for a NullDispatcher until its callback returns. The callback runs
 * queries, which yield, so other coroutines run while the static is swapped, and
 * overlapping calls put it back in the wrong order.
 *
 * The static itself cannot be made per coroutine, so the objects it holds decide per
 * call instead: this class wraps the real dispatcher, and MutedModelEventDispatcher
 * stands in for NullDispatcher. Both mute an event only when withoutEvents() is on the
 * stack of the coroutine that fires it. It then does not matter which one is in place.
 */
class ModelEventDispatcher implements DispatcherContract
{
    use ForwardsCalls;

    private const USED_WITHOUT_EVENTS = 'octane.used_without_model_events';

    private static bool $usedOutsideCoroutine = false;

    public function __construct(protected DispatcherContract $dispatcher) {}

    /**
     * Wrap the dispatcher Eloquent uses in this worker.
     */
    public static function install(): void
    {
        $dispatcher = Model::getEventDispatcher();

        if ($dispatcher !== null && ! $dispatcher instanceof self) {
            Model::setEventDispatcher(new self($dispatcher));
        }
    }

    public function dispatch($event, $payload = [], $halt = false)
    {
        return $this->muted() ? null : $this->dispatcher->dispatch($event, $payload, $halt);
    }

    public function until($event, $payload = [])
    {
        return $this->muted() ? null : $this->dispatcher->until($event, $payload);
    }

    public function push($event, $payload = [])
    {
        if (! $this->muted()) {
            $this->dispatcher->push($event, $payload);
        }
    }

    public function listen($events, $listener = null)
    {
        $this->dispatcher->listen($events, $listener);
    }

    public function hasListeners($eventName)
    {
        return $this->dispatcher->hasListeners($eventName);
    }

    public function subscribe($subscriber)
    {
        $this->dispatcher->subscribe($subscriber);
    }

    public function flush($event)
    {
        $this->dispatcher->flush($event);
    }

    public function forget($event)
    {
        $this->dispatcher->forget($event);
    }

    public function forgetPushed()
    {
        $this->dispatcher->forgetPushed();
    }

    public function __call($method, $parameters)
    {
        return $this->forwardDecoratedCallTo($this->dispatcher, $method, $parameters);
    }

    /**
     * Determine if the current coroutine is inside Model::withoutEvents().
     */
    protected function muted(): bool
    {
        // Walking the stack is only worth it for the few requests that muted events.
        if (! self::hasUsedWithoutEvents()) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (self::isWithoutEvents($frame)) {
                return true;
            }
        }

        return false;
    }

    protected static function isWithoutEvents(array $frame): bool
    {
        return ($frame['function'] ?? null) === 'withoutEvents'
            && is_a($frame['class'] ?? '', Model::class, true);
    }

    protected static function rememberUse(): void
    {
        if (Coroutine::getCid() > 0) {
            Coroutine::getContext()[self::USED_WITHOUT_EVENTS] = true;
        } else {
            self::$usedOutsideCoroutine = true;
        }
    }

    private static function hasUsedWithoutEvents(): bool
    {
        return Coroutine::getCid() > 0
            ? isset(Coroutine::getContext()[self::USED_WITHOUT_EVENTS])
            : self::$usedOutsideCoroutine;
    }
}
