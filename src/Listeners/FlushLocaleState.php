<?php

namespace Laravel\Octane\Listeners;

use Carbon\Laravel\ServiceProvider as CarbonServiceProvider;
use Illuminate\Contracts\Translation\Translator as TranslatorContract;
use Illuminate\Translation\Translator;
use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushLocaleState
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     */
    public function handle($event): void
    {
        if (! RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'translator', TranslatorContract::class, Translator::class)) {
            $config = $event->sandbox->make('config');

            tap($event->sandbox->make('translator'), function ($translator) use ($config) {
                $translator->setLocale($config->get('app.locale'));
                $translator->setFallback($config->get('app.fallback_locale'));
            });
        }

        $provider = tap(new CarbonServiceProvider($event->app))->updateLocale();

        collect($event->sandbox->getProviders($provider))
            ->values()
            ->whenNotEmpty(fn ($providers) => $providers->first()->setAppGetter(fn () => $event->sandbox));
    }
}
