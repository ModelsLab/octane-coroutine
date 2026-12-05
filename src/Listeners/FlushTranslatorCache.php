<?php

namespace Laravel\Octane\Listeners;

use Illuminate\Contracts\Translation\Translator as TranslatorContract;
use Illuminate\Support\NamespacedItemResolver;
use Illuminate\Translation\Translator;
use Laravel\Octane\Swoole\Coroutine\RequestScope;

class FlushTranslatorCache
{
    /**
     * Handle the event.
     *
     * @param  mixed  $event
     * @return void
     */
    public function handle($event)
    {
        if (RequestScope::hasUnresolvedScopedBinding($event->sandbox, 'translator', TranslatorContract::class, Translator::class)) {
            return;
        }

        if (! $event->sandbox->resolved('translator')) {
            return;
        }

        $translator = $event->sandbox->make('translator');

        if ($translator instanceof NamespacedItemResolver) {
            $translator->flushParsedKeys();
        }
    }
}
