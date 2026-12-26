<?php

namespace Laravel\Octane\Swoole\Coroutine;

use GuzzleHttp\Promise\TaskQueue;
use GuzzleHttp\Promise\TaskQueueInterface;
use GuzzleHttp\Promise\Utils;
use Swoole\Coroutine;

/**
 * Coroutine-isolated Guzzle promise TaskQueue.
 *
 * Guzzle's Utils::queue() caches a single static TaskQueue per PHP process.
 * Under Swoole coroutines (SWOOLE_HOOK_ALL), concurrent requests performing
 * Guzzle or AWS SDK/Flysystem calls share that static queue: when coroutine A
 * suspends on I/O inside Promise::wait(), coroutine B's TaskQueue::run() drains
 * coroutine A's callbacks, settling or rejecting promises twice ("LogicException:
 * The promise is already rejected" / "Invoking the wait callback did not resolve
 * the promise").
 *
 * Storing a separate TaskQueue(withShutdown: false) inside each coroutine's
 * Swoole\Coroutine::getContext() isolates promise execution per request without
 * leaking register_shutdown_function() closures across long-lived workers.
 */
final class CoroutineGuzzleTaskQueue implements TaskQueueInterface
{
    private const CONTEXT_KEY = '__octane_guzzle_task_queue';

    private ?TaskQueue $fallbackQueue = null;

    /**
     * Install the coroutine-isolated task queue into Guzzle when guzzlehttp/promises is present.
     */
    public static function install(): bool
    {
        if (! class_exists(Utils::class) || ! interface_exists(TaskQueueInterface::class)) {
            return false;
        }

        if (Utils::queue() instanceof self) {
            return true;
        }

        Utils::queue(new self);

        return true;
    }

    public function isEmpty(): bool
    {
        return $this->queue()->isEmpty();
    }

    public function add(callable $task): void
    {
        $this->queue()->add($task);
    }

    public function run(): void
    {
        $this->queue()->run();
    }

    public function disableShutdown(): void
    {
        $this->queue()->disableShutdown();
    }

    private function queue(): TaskQueue
    {
        $context = class_exists(Coroutine::class) ? Coroutine::getContext() : null;

        if ($context === null) {
            return $this->fallbackQueue ??= new TaskQueue;
        }

        return $context[self::CONTEXT_KEY] ??= new TaskQueue(false);
    }
}
