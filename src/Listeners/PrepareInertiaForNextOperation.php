<?php

namespace Laravel\Octane\Listeners;

use Inertia\ResponseFactory;
use Laravel\Octane\Swoole\Coroutine\RequestScope;

class PrepareInertiaForNextOperation
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, ResponseFactory::class)) {
            return;
        }

        if (! $event->sandbox->resolved(ResponseFactory::class)) {
            return;
        }

        $factory = $event->sandbox->make(ResponseFactory::class);

        if (method_exists($factory, 'flushShared')) {
            $factory->flushShared();
        }
    }
}
