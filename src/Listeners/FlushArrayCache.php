<?php

namespace Laravel\Octane\Listeners;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushArrayCache
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'cache', CacheFactory::class, 'cache.store', CacheRepository::class)) {
            return;
        }

        if (config('cache.stores.array')) {
            $event->sandbox->make('cache')->store('array')->flush();
        }
    }
}
