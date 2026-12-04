<?php

namespace Laravel\Octane\Listeners;

use Illuminate\Foundation\Vite;
use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushVite
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     * @return void
     */
    public function handle($event)
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, Vite::class)) {
            return;
        }

        if (! $event->sandbox->resolved(Vite::class)) {
            return;
        }

        $vite = $event->sandbox->make(Vite::class);

        if (method_exists($vite, 'flush')) {
            $vite->flush();
        }
    }
}
