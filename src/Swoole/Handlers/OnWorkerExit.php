<?php

namespace Laravel\Octane\Swoole\Handlers;

use Laravel\Octane\Swoole\Coroutine\Monitor;
use Swoole\Timer;

/**
 * Lets a retiring worker leave as soon as its last request is done.
 *
 * Swoole ends a worker when its event loop is empty, or by force after
 * max_wait_time. A repeating timer never ends, so with one (the pool pruner,
 * for example) every reload, every recycle after max_requests and every
 * server stop took the full max_wait_time, and the old worker kept its memory
 * and its database connections until then.
 */
class OnWorkerExit
{
    /**
     * Handle the "workerexit" Swoole event, which repeats until the event loop is empty.
     */
    public function __invoke(): void
    {
        // The open requests still need their timeout sweep.
        if (Monitor::getActiveRequestCount() > 0) {
            return;
        }

        foreach (Timer::list() as $timerId) {
            // One-shot timers end by themselves and may still have work to do.
            if ((Timer::info($timerId)['interval'] ?? 0) > 0) {
                Timer::clear($timerId);
            }
        }
    }
}
