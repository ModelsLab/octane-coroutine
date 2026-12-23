<?php

namespace Laravel\Octane\Swoole\Timeouts;

use Laravel\Octane\Swoole\Coroutine\Context;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

/**
 * Enforces "max_execution_time" for the requests of one worker.
 *
 * This runs inside the worker on purpose. Coroutine ids and response objects
 * only mean something in the process that created them: the master can neither
 * see nor cancel a worker's coroutine, and a 408 written to the raw connection
 * from the master leaves the worker's own response alive.
 *
 * Ending the request through its own response object keeps the response and the
 * connection in step.
 */
class RequestDeadlines
{
    /**
     * @var array<int, \Laravel\Octane\Swoole\Timeouts\RequestDeadline>
     */
    protected array $active = [];

    protected ?int $timerId = null;

    /**
     * @param  \Swoole\Http\Server|object|null  $server
     * @param  \Swoole\Table|object|null  $timerTable  Shared table the master uses to detect a blocked worker.
     */
    public function __construct(
        protected $server,
        protected int $workerId,
        protected int $workerPid,
        protected int $maxExecutionTime,
        protected int $sweepIntervalMs = 5000,
        protected $timerTable = null,
        protected bool $cancelCoroutines = false,
    ) {}

    /**
     * Start the clock for the request handled by the given coroutine.
     */
    public function start(int $cid, object $response, int $fd): RequestDeadline
    {
        $deadline = new RequestDeadline($response, $fd, microtime(true), function () use ($cid) {
            if (isset($this->active[$cid])) {
                $this->confirmAlive($cid, $this->active[$cid]);
            }
        });

        $this->active[$cid] = $deadline;

        Context::set(RequestDeadline::CONTEXT_KEY, $deadline);

        if ($this->maxExecutionTime > 0) {
            $this->confirmAlive($cid, $deadline);
            $this->armTimer();
        }

        return $deadline;
    }

    /**
     * Stop the clock. Safe to call more than once.
     */
    public function finish(int $cid): void
    {
        unset($this->active[$cid]);

        $this->timerTable?->del($this->key($cid));

        // An armed timer keeps the event loop of a retiring worker alive.
        if ($this->active === []) {
            $this->clearTimer();
        }
    }

    public function count(): int
    {
        return count($this->active);
    }

    /**
     * End every overdue request.
     *
     * @return array<int, int> The coroutine ids that were timed out.
     */
    public function sweep(?float $now = null): array
    {
        $now ??= microtime(true);
        $expired = [];

        foreach ($this->active as $cid => $deadline) {
            // The application may have ended the response itself.
            $deadline->responseSent();

            if (! $deadline->expired && $deadline->isOverdue($now, $this->maxExecutionTime)) {
                $this->expire($cid, $deadline, $now);
                $expired[] = $cid;
            }

            $this->confirmAlive($cid, $deadline);
        }

        return $expired;
    }

    protected function expire(int $cid, RequestDeadline $deadline, float $now): void
    {
        // Set first: ending the response can yield, and from here on the
        // request's own coroutine must not touch the socket.
        $deadline->expired = true;

        error_log(sprintf(
            '⏱️ Request timeout: Coroutine #%d ran %ds, exceeded %ds max execution time (worker #%d, PID %d, fd %d)%s',
            $cid,
            (int) ($now - $deadline->startedAt),
            $this->maxExecutionTime,
            $this->workerId,
            $this->workerPid,
            $deadline->fd,
            $deadline->responding ? '; response already started, closing the connection' : '',
        ));

        try {
            if ($deadline->responding) {
                // A second status line inside a started response would corrupt it.
                $this->server?->close($deadline->fd);
            } elseif ($deadline->response->isWritable()) {
                $deadline->response->status(408);
                $deadline->response->header('Content-Type', 'application/json');
                $deadline->response->end(json_encode([
                    'error' => 'Request Timeout',
                    'message' => "Request exceeded maximum execution time of {$this->maxExecutionTime} seconds",
                ]));
            }
        } catch (Throwable $e) {
            error_log("⚠️ Could not end timed out request on fd {$deadline->fd}: ".$e->getMessage());
        }

        if ($this->cancelCoroutines) {
            $this->cancel($cid);
        }
    }

    protected function cancel(int $cid): void
    {
        try {
            if (! Coroutine::cancel($cid, true)) {
                error_log("⚠️ Coroutine #{$cid} could not be cancelled; it runs on without a client");
            }
        } catch (Throwable $e) {
            error_log("⚠️ Coroutine #{$cid} could not be cancelled: ".$e->getMessage());
        }
    }

    /**
     * Tell the master that this worker's event loop still runs.
     */
    protected function confirmAlive(int $cid, RequestDeadline $deadline): void
    {
        if ($this->timerTable === null || $this->maxExecutionTime <= 0 || ! isset($this->active[$cid])) {
            return;
        }

        $stored = $this->timerTable->set($this->key($cid), [
            'worker_pid' => $this->workerPid,
            'time' => time(),
            // Without a connection the master leaves it alone and only watches the worker.
            'fd' => $deadline->answered ? 0 : $deadline->fd,
        ]);

        if (! $stored) {
            error_log("⚠️ Timer table full! Could not track coroutine #{$cid}. Consider increasing max_timer_table_size.");
        }
    }

    /**
     * Coroutine ids start at 1 in every worker process, so the id alone is not
     * a key. Neither is the worker id: during a graceful reload the retiring
     * process and its replacement both use it.
     */
    protected function key(int $cid): string
    {
        return $this->workerPid.':'.$cid;
    }

    protected function armTimer(): void
    {
        $this->timerId ??= Timer::tick($this->sweepIntervalMs, fn () => $this->sweep()) ?: null;
    }

    protected function clearTimer(): void
    {
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);

            $this->timerId = null;
        }
    }
}
