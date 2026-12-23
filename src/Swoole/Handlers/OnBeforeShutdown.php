<?php

namespace Laravel\Octane\Swoole\Handlers;

use Laravel\Octane\Swoole\OpenRequests;
use Swoole\Timer;

/**
 * Stops the master process once the open requests have their responses.
 *
 * The master owns the client connections: when it ends, every open request
 * loses its response. Its event loop ends when no timer is left, and its own
 * repeating timers (timeout sweep, tick) never end by themselves, so a stop
 * used to last until the process was killed.
 */
class OnBeforeShutdown
{
    protected const CHECK_INTERVAL_MS = 100;

    protected const QUIET_CHECKS = 2;

    public function __construct(
        protected OpenRequests $openRequests,
        protected float $maxWaitSeconds = 60,
    ) {}

    /**
     * Handle the "beforeshutdown" Swoole event.
     *
     * @param  \Swoole\Http\Server  $server
     */
    public function __invoke($server): void
    {
        $deadline = microtime(true) + $this->maxWaitSeconds;
        $quiet = 0;

        // From now on each response closes its connection. Clients with a
        // keep-alive connection could otherwise send requests without an end.
        $this->openRequests->stop();

        Timer::tick(self::CHECK_INTERVAL_MS, function () use ($server, $deadline, &$quiet) {
            // Swoole also counts a request that no worker has started yet, and
            // the table the ones of workers that already retire.
            $open = max((int) ($server->stats()['concurrency'] ?? 0), $this->openRequests->total());
            $quiet = $open > 0 ? 0 : $quiet + 1;

            if ($quiet < self::QUIET_CHECKS && microtime(true) < $deadline) {
                return;
            }

            if ($open > 0) {
                error_log("⚠️ Server stops with {$open} open requests after {$this->maxWaitSeconds}s");
            }

            Timer::clearAll();
        });
    }
}
