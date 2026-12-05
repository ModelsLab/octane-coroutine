<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Psr\Log\LoggerInterface;

class FlushLogContext
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'log', LoggerInterface::class)) {
            return;
        }

        if (! $event->sandbox->resolved('log')) {
            return;
        }

        if (method_exists($event->sandbox['log'], 'flushSharedContext')) {
            $event->sandbox['log']->flushSharedContext();
        }

        if (method_exists($event->sandbox['log']->driver(), 'withoutContext')) {
            $event->sandbox['log']->withoutContext();
        }

        if (method_exists($event->sandbox['log'], 'withoutContext')) {
            $event->sandbox['log']->withoutContext();
        }
    }
}
