<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Closure;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

/**
 * Warns when one worker responds late.
 *
 * All requests of a worker share one event loop. A call that does not yield (a
 * long calculation, a driver without a coroutine hook) stops every other request
 * of that worker, and nothing else in the server shows it: the slow requests
 * look slow for no reason. This measures how late a short timer fires while
 * requests are open, and logs what ran in that time. The block can start up to
 * one check interval before the timer is due, so the real time is a little longer.
 */
class WorkerLoad
{
    protected const CHECK_INTERVAL_MS = 250;

    protected const REPORT_INTERVAL_SECONDS = 60;

    protected const MAX_CANDIDATES = 5;

    /** @var array<int, float> Start time of every open request, by coroutine id. */
    protected array $open = [];

    /** @var array<int, string> */
    protected array $labels = [];

    /** @var list<array{string, float}> Label and seconds of requests that ended since the last check. */
    protected array $ended = [];

    protected int $endedCount = 0;

    protected ?float $dueAt = null;

    protected float $cpuAtArm = 0.0;

    protected float $lastReportAt = 0.0;

    protected int $lateChecks = 0;

    protected float $worstDelay = 0.0;

    /**
     * @param  int  $warningMs  Delay that is worth a warning; 0 turns the monitor off.
     * @param  \Closure(string): void|null  $log
     */
    public function __construct(
        protected int $workerId,
        protected int $warningMs = 500,
        protected ?Closure $log = null,
    ) {}

    public function start(int $cid): void
    {
        if ($this->warningMs <= 0) {
            return;
        }

        $this->open[$cid] = $this->now();

        if ($this->dueAt === null) {
            $this->arm();
        }
    }

    /**
     * Remember the route while the request still exists. Only the pattern is
     * kept: the real path can hold tokens and personal data.
     */
    public function label(int $cid, object $request): void
    {
        if (isset($this->open[$cid])) {
            $this->labels[$cid] = $this->describe($request);
        }
    }

    public function finish(int $cid): void
    {
        if (! isset($this->open[$cid])) {
            return;
        }

        $seconds = $this->now() - $this->open[$cid];
        $this->endedCount++;

        if ($seconds * 1000 >= $this->warningMs) {
            $this->ended[] = [$this->labels[$cid] ?? 'unknown route', $seconds];
        }

        unset($this->open[$cid], $this->labels[$cid]);
    }

    /**
     * Timer callback: compare the time it fired with the time it was due.
     */
    public function check(): void
    {
        if ($this->dueAt === null) {
            return;
        }

        $delay = $this->now() - $this->dueAt;

        if ($delay * 1000 >= $this->warningMs) {
            $this->lateChecks++;
            $this->worstDelay = max($this->worstDelay, $delay);

            if ($this->now() - $this->lastReportAt >= self::REPORT_INTERVAL_SECONDS || $this->lastReportAt === 0.0) {
                $this->report($delay);
            }
        }

        $this->ended = [];
        $this->endedCount = 0;
        $this->dueAt = null;

        // An armed timer keeps the event loop of a retiring worker alive.
        if ($this->open !== []) {
            $this->arm();
        }
    }

    protected function arm(): void
    {
        $this->dueAt = $this->now() + self::CHECK_INTERVAL_MS / 1000;
        $this->cpuAtArm = $this->cpuSeconds();

        // Not a repeating timer: that one drops the runs it missed, so a worker
        // that is always late would look healthy.
        if (! $this->schedule(self::CHECK_INTERVAL_MS, fn () => $this->check())) {
            $this->dueAt = null;
        }
    }

    protected function report(float $delay): void
    {
        $elapsed = $delay + self::CHECK_INTERVAL_MS / 1000;
        $candidates = $this->candidates($delay);

        $this->write(sprintf(
            '⚠️ Worker #%d responds late: its event loop was blocked for at least %d ms (limit %d ms, CPU %d%% in that time). '
            .'Open requests: %d, ended in that time: %d. %s. Late checks since the last report: %d, worst %d ms.',
            $this->workerId,
            round($delay * 1000),
            $this->warningMs,
            min(100, 100 * ($this->cpuSeconds() - $this->cpuAtArm) / $elapsed),
            count($this->open),
            $this->endedCount,
            $candidates === []
                ? 'No single request ran that long: the worker has too many requests, or its host has no free CPU'
                : 'Possible cause: '.implode(', ', $candidates),
            $this->lateChecks,
            round($this->worstDelay * 1000),
        ));

        $this->lastReportAt = $this->now();
        $this->lateChecks = 0;
        $this->worstDelay = 0.0;
    }

    /**
     * Requests that ran at least as long as the delay. The shortest come first:
     * a long one was most likely waiting for something else.
     *
     * @return list<string>
     */
    protected function candidates(float $delay): array
    {
        $requests = $this->ended;

        foreach ($this->open as $cid => $startedAt) {
            $requests[] = [$cid, $this->now() - $startedAt];
        }

        $requests = array_filter($requests, fn (array $request) => $request[1] >= $delay);
        usort($requests, fn (array $a, array $b) => $a[1] <=> $b[1]);

        return array_map(fn (array $request) => sprintf(
            '%s (%d ms)',
            is_int($request[0]) ? $this->labelOfOpen($request[0]) : $request[0],
            round($request[1] * 1000),
        ), array_slice($requests, 0, self::MAX_CANDIDATES));
    }

    protected function labelOfOpen(int $cid): string
    {
        if (isset($this->labels[$cid])) {
            return $this->labels[$cid];
        }

        try {
            $scope = Coroutine::getContext($cid)['octane.request_scope'] ?? null;
            $request = $scope?->get('request');

            return is_object($request) ? $this->describe($request) : 'unknown route';
        } catch (Throwable) {
            return 'unknown route';
        }
    }

    protected function describe(object $request): string
    {
        try {
            $route = $request->route();

            return $request->getMethod().' '.(is_object($route) ? $route->uri() : 'unknown route');
        } catch (Throwable) {
            return 'unknown route';
        }
    }

    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * CPU time of this process. A low share during a delay means that the
     * worker was waiting in a blocking call, not calculating.
     */
    protected function cpuSeconds(): float
    {
        $usage = getrusage();

        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }

    protected function schedule(int $ms, Closure $callback): bool
    {
        return Timer::after($ms, $callback) !== false;
    }

    protected function write(string $message): void
    {
        $this->log === null ? error_log($message) : ($this->log)($message);
    }
}
