<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushQueuedCookies
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'cookie')) {
            return;
        }

        if (! $event->sandbox->resolved('cookie')) {
            return;
        }

        $event->sandbox->make('cookie')->flushQueuedCookies();
    }
}
