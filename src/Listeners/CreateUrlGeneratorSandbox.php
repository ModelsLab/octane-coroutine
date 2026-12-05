<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;

class CreateUrlGeneratorSandbox
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'url')) {
            return;
        }

        $event->sandbox->instance('url', clone $event->sandbox['url']);
    }
}
