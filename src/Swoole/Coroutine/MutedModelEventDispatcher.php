<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Events\NullDispatcher;

/**
 * Takes the place of Laravel's NullDispatcher in a worker, see ModelEventDispatcher.
 */
class MutedModelEventDispatcher extends ModelEventDispatcher
{
    /**
     * Somebody made this one for another purpose than withoutEvents(): never fire.
     */
    private bool $alwaysMuted = false;

    public function __construct(DispatcherContract $dispatcher)
    {
        // Overlapping calls wrap each other's object. One layer is enough.
        parent::__construct($dispatcher instanceof self && ! $dispatcher->alwaysMuted ? $dispatcher->dispatcher : $dispatcher);

        if (self::isWithoutEvents(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [])) {
            self::rememberUse();
        } else {
            $this->alwaysMuted = true;
        }
    }

    /**
     * Must run before anything loads Laravel's own class.
     */
    public static function replaceNullDispatcher(): bool
    {
        if (class_exists(NullDispatcher::class, false)) {
            return is_a(NullDispatcher::class, self::class, true);
        }

        return class_alias(self::class, NullDispatcher::class);
    }

    protected function muted(): bool
    {
        return $this->alwaysMuted || parent::muted();
    }
}
