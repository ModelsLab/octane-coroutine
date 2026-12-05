<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Monolog\ResettableInterface;
use Psr\Log\LoggerInterface;

class FlushMonologState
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

        collect($event->sandbox->make('log')->getChannels())
            ->map->getLogger()
            ->filter(function ($logger) {
                return $logger instanceof ResettableInterface;
            })->each->reset();
    }
}
