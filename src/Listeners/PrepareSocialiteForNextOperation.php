<?php

namespace Laravel\Octane\Listeners;

use Laravel\Octane\Swoole\Coroutine\RequestScope;
use Laravel\Socialite\Contracts\Factory;

class PrepareSocialiteForNextOperation
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, Factory::class, 'Laravel\\Socialite\\SocialiteManager')) {
            return;
        }

        if (! $event->sandbox->resolved(Factory::class)) {
            return;
        }

        $factory = $event->sandbox->make(Factory::class);

        if (! method_exists($factory, 'forgetDrivers')) {
            return;
        }

        $factory->forgetDrivers();
        $factory->setContainer($event->sandbox);
    }
}
