<?php

namespace Tests\Unit;

use Laravel\Octane\Swoole\Coroutine\Monitor;
use Laravel\Octane\Swoole\Handlers\OnBeforeShutdown;
use Laravel\Octane\Swoole\Handlers\OnWorkerExit;
use Laravel\Octane\Swoole\OpenRequests;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Runtime;
use Swoole\Timer;

class GracefulStopTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole is required.');
        }
    }

    protected function tearDown(): void
    {
        if (extension_loaded('swoole')) {
            Timer::clearAll();
            Monitor::clearRequestCoroutines();
        }

        parent::tearDown();
    }

    public function test_a_retiring_worker_drops_repeating_timers_after_its_last_request(): void
    {
        $seen = [];
        $oneShotRan = false;

        Coroutine\run(function () use (&$seen, &$oneShotRan) {
            $repeating = Timer::tick(1000, fn () => null);
            Timer::after(60, function () use (&$oneShotRan) {
                $oneShotRan = true;
            });
            Monitor::registerRequestCoroutine(123);

            (new OnWorkerExit)();
            $seen['open request'] = Timer::exists($repeating);

            Monitor::unregisterRequestCoroutine(123);
            (new OnWorkerExit)();
            $seen['no request'] = Timer::exists($repeating);
        });

        $this->assertSame(['open request' => true, 'no request' => false], $seen);
        $this->assertTrue($oneShotRan, 'work that ends by itself still runs');
    }

    public function test_the_master_waits_for_open_requests_and_then_ends(): void
    {
        $server = new CountingServer([2, 1, 0, 1, 0, 0]);
        $startedAt = microtime(true);

        Coroutine\run(function () use ($server) {
            Timer::tick(5000, fn () => null);
            (new OnBeforeShutdown(OpenRequests::create(), 30))($server);
        });

        $this->assertSame([], $server->open, 'one quiet check is not enough: a request can follow on the same connection');
        $this->assertLessThan(3, microtime(true) - $startedAt);
    }

    public function test_the_master_does_not_wait_for_ever(): void
    {
        $server = new CountingServer(array_fill(0, 100, 1));
        $log = tempnam(sys_get_temp_dir(), 'stop');
        $previous = ini_set('error_log', $log);

        try {
            Coroutine\run(fn () => (new OnBeforeShutdown(OpenRequests::create(), 0.35))($server));
            $this->assertStringContainsString('stops with 1 open requests', file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertGreaterThan(90, count($server->open));
    }

    public function test_it_counts_open_requests_of_every_living_worker_only(): void
    {
        if (! extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl is required.');
        }

        $previousHooks = Runtime::getHookFlags();
        Runtime::setHookFlags(0);
        $openRequests = OpenRequests::create();
        [$here, $there] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

        try {
            if (($worker = pcntl_fork()) === 0) {
                $openRequests->started();
                $openRequests->started();
                $openRequests->finished();
                fwrite($there, 'x');
                fread($there, 1);
                posix_kill(posix_getpid(), SIGKILL);
            }

            $openRequests->started();
            fread($here, 1);
            $this->assertSame(2, $openRequests->total());

            // It ends with an open request, as after a crash.
            fwrite($here, 'x');
            pcntl_waitpid($worker, $status);
            $this->assertSame(1, $openRequests->total());

            $openRequests->forgetEndedWorkers();
            $openRequests->finished();
            $this->assertSame(0, $openRequests->total());
        } finally {
            Runtime::setHookFlags($previousHooks);
        }
    }
}

class CountingServer
{
    public function __construct(public array $open) {}

    public function stats(): array
    {
        return ['concurrency' => array_shift($this->open) ?? 0];
    }
}
