<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushAuthenticationState
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'auth', 'auth.driver')) {
            return;
        }

        if ($event->sandbox->resolved('auth.driver')) {
            $event->sandbox->forgetInstance('auth.driver');
        }

        if ($event->sandbox->resolved('auth')) {
            with($event->sandbox->make('auth'), function ($auth) use ($event) {
                $auth->setApplication($event->sandbox);
                $auth->forgetGuards();
            });
        }
    }
}
