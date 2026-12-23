<?php

namespace Laravel\Octane\Swoole\Actions;

use Laravel\Octane\Swoole\SwooleExtension;
use Swoole\Http\Response;
use Swoole\Http\Server;

/**
 * The master's safety net for requests that exceed the maximum execution time.
 *
 * A healthy worker ends its own overdue requests, see RequestDeadlines. This
 * action only covers workers that cannot do so because they are blocked.
 */
class EnsureRequestsDontExceedMaxExecutionTime
{
    public function __construct(
        protected SwooleExtension $extension,
        protected $timerTable,
        protected $maxExecutionTime,
        protected ?Server $server = null,
        protected int|string|null $fallbackSignal = SIGTERM,
        protected int $graceSeconds = 10,
    ) {
        $this->fallbackSignal = self::normalizeFallbackSignal($this->fallbackSignal);
    }

    /**
     * End the requests of workers whose event loop has stopped running.
     *
     * Each worker times out its own requests (see RequestDeadlines) and, while
     * doing so, refreshes the "time" of its rows. A row that nobody refreshed
     * for longer than the budget therefore belongs to a worker that is blocked
     * in a call Swoole cannot suspend, or that died. Only the master can still
     * answer those clients.
     *
     * @return void
     */
    public function __invoke()
    {
        $rows = [];

        foreach ($this->timerTable as $key => $row) {
            if ((time() - $row['time']) > $this->maxExecutionTime + $this->graceSeconds) {
                $rows[$key] = $row;
            }
        }

        $signalled = [];

        foreach ($rows as $key => $row) {
            // Double-check that this entry is still for the same request
            if ($this->timerTable->get($key, 'fd') !== $row['fd']) {
                continue;
            }

            $this->timerTable->del($key);

            $silent = time() - $row['time'];

            error_log("🧱 Worker (PID: {$row['worker_pid']}) is blocked: request {$key} on fd {$row['fd']} got no attention for {$silent}s, max execution time is {$this->maxExecutionTime}s");

            $this->endConnection($row['fd']);

            // A crashed worker leaves its rows behind; its PID may be reused.
            if (! isset($signalled[$row['worker_pid']]) && $this->workerIsRunning($row['worker_pid'])) {
                $signalled[$row['worker_pid']] = true;

                error_log("⚠️ Sending {$this->fallbackSignalName()} to blocked worker (PID: {$row['worker_pid']})");

                $this->extension->dispatchProcessSignal($row['worker_pid'], $this->fallbackSignal);
            }
        }
    }

    /**
     * Answer the client and close its connection.
     *
     * Closing is not optional: the blocked worker may still wake up and write to it.
     */
    protected function endConnection(int $fd): void
    {
        // Zero: the request is already answered.
        if ($fd === 0 || ! $this->server instanceof Server || ! $this->server->exists($fd)) {
            return;
        }

        try {
            $response = Response::create($this->server, $fd);

            if ($response) {
                $response->status(408);
                $response->header('Content-Type', 'application/json');
                $response->header('Connection', 'close');
                $response->end(json_encode([
                    'error' => 'Request Timeout',
                    'message' => "Request exceeded maximum execution time of {$this->maxExecutionTime} seconds",
                ]));
            }
        } catch (\Throwable $e) {
            error_log('⚠️ Could not send 408 response: '.$e->getMessage());
        } finally {
            $this->server->close($fd);
        }
    }

    protected function workerIsRunning(int $pid): bool
    {
        return posix_kill($pid, 0);
    }

    public static function normalizeFallbackSignal(int|string|null $signal): int
    {
        if (is_int($signal)) {
            return in_array($signal, [SIGTERM, SIGKILL], true) ? $signal : SIGTERM;
        }

        $signal = strtoupper(trim((string) $signal));

        return match ($signal) {
            'KILL', 'SIGKILL', (string) SIGKILL => SIGKILL,
            default => SIGTERM,
        };
    }

    protected function fallbackSignalName(): string
    {
        return $this->fallbackSignal === SIGKILL ? 'SIGKILL' : 'SIGTERM';
    }
}
