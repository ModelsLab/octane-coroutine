<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushSessionState
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'session', 'session.store')) {
            return;
        }

        if (! $event->sandbox->resolved('session')) {
            return;
        }

        $driver = $event->sandbox->make('session')->driver();

        $driver->flush();
        $driver->regenerate();
    }
}
