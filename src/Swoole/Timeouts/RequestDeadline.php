<?php

namespace Laravel\Octane\Swoole\Timeouts;

use Laravel\Octane\Swoole\Coroutine\Context;

/**
 * The timeout state of one in-flight request.
 *
 * It travels with the request in its coroutine context, so the client that
 * sends the response and the sweep that ends an overdue request agree on who
 * owns the socket.
 */
final class RequestDeadline
{
    public const CONTEXT_KEY = 'octane.request_deadline';

    /**
     * The sweep already answered the client. Nothing else may be written.
     */
    public bool $expired = false;

    /**
     * The first byte of the response may be on the wire.
     */
    public bool $responding = false;

    /**
     * The response is complete. What the coroutine still does, such as terminable
     * middleware and deferred callbacks, no longer concerns the connection.
     */
    public bool $answered = false;

    public float $lastActivityAt;

    /**
     * @param  \Swoole\Http\Response|object  $response
     */
    public function __construct(
        public readonly object $response,
        public readonly int $fd,
        public readonly float $startedAt,
        private readonly ?\Closure $onAnswered = null,
    ) {
        $this->lastActivityAt = $startedAt;
    }

    public static function current(): ?self
    {
        $deadline = Context::get(self::CONTEXT_KEY);

        return $deadline instanceof self ? $deadline : null;
    }

    /**
     * Record that response bytes are about to be, or were just, sent.
     */
    public function touch(): void
    {
        $this->responding = true;
        $this->lastActivityAt = microtime(true);
    }

    /**
     * Record that the response is complete, if it is.
     */
    public function responseSent(): void
    {
        if (! $this->answered && ! $this->response->isWritable()) {
            $this->answered = true;

            if ($this->onAnswered !== null) {
                ($this->onAnswered)();
            }
        }
    }

    /**
     * A request that has not answered yet gets a fixed budget. Once it streams,
     * the budget restarts with every chunk, so only a silent stream runs out.
     */
    public function isOverdue(float $now, int $maxExecutionTime): bool
    {
        if ($this->answered) {
            return false;
        }

        return $now - ($this->responding ? $this->lastActivityAt : $this->startedAt) > $maxExecutionTime;
    }
}
