<?php

namespace Tests\Unit;

use Laravel\Octane\Swoole\Timeouts\RequestDeadline;
use Laravel\Octane\Swoole\Timeouts\RequestDeadlines;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * @requires extension swoole
 */
class RequestDeadlinesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole is required.');
        }
    }

    public function test_an_overdue_request_is_ended_through_its_own_response(): void
    {
        $this->run_(function () {
            $deadlines = $this->deadlines($server = new RecordingServer);
            $overdue = $deadlines->start(1, $slow = new RecordingResponse, 11);
            $deadlines->start(2, $other = new RecordingResponse, 12);

            $this->assertSame([], $deadlines->sweep($overdue->startedAt + 4));
            $this->assertSame([1, 2], $deadlines->sweep($overdue->startedAt + 6));

            $this->assertSame(408, $slow->status);
            $this->assertSame(1, $slow->ended);
            $this->assertTrue($overdue->expired);
            $this->assertSame([], $server->closed, 'the connection stays usable for the next request');

            $this->assertSame([], $deadlines->sweep($overdue->startedAt + 60), 'a request is timed out once');
            $this->assertSame(1, $slow->ended);

            $deadlines->finish(1);
            $deadlines->finish(2);
        });
    }

    public function test_a_stream_is_ended_only_after_a_silent_budget(): void
    {
        $this->run_(function () {
            $deadlines = $this->deadlines($server = new RecordingServer);
            $deadline = $deadlines->start(1, $response = new RecordingResponse, 11);
            $deadline->touch();
            $deadline->lastActivityAt = $deadline->startedAt + 100;

            $this->assertSame([], $deadlines->sweep($deadline->startedAt + 104));
            $this->assertSame([1], $deadlines->sweep($deadline->startedAt + 106));

            $this->assertNull($response->status, 'a second status line would corrupt the started response');
            $this->assertSame([11], $server->closed);
            $deadlines->finish(1);
        });
    }

    public function test_work_after_the_response_never_touches_the_connection(): void
    {
        $this->run_(function () {
            $table = new RecordingTable;
            $deadlines = $this->deadlines($server = new RecordingServer, 100, $table);

            // One response the client reported, one the application ended itself.
            $reported = $deadlines->start(1, $first = new RecordingResponse, 11);
            $reported->touch();
            $first->end('page');
            $reported->responseSent();
            $this->assertSame(0, $table->rows['100:1']['fd'], 'the master must not close it either');

            $deadlines->start(2, $second = new RecordingResponse, 12);
            $second->end('page');

            $this->assertSame([], $deadlines->sweep($reported->startedAt + 60));
            $this->assertSame([], $server->closed);
            $this->assertNull($first->status);
            $this->assertSame(0, $table->rows['100:2']['fd']);
            $this->assertCount(2, $table->rows, 'a worker that blocks now must still be found');

            $deadlines->finish(1);
            $deadlines->finish(2);
        });
    }

    public function test_workers_with_equal_coroutine_ids_do_not_share_rows(): void
    {
        $this->run_(function () {
            $table = new RecordingTable;
            $first = $this->deadlines(new RecordingServer, 100, $table);
            $second = $this->deadlines(new RecordingServer, 200, $table);

            $first->start(3, new RecordingResponse, 11);
            $second->start(3, new RecordingResponse, 12);
            $this->assertSame(['100:3', '200:3'], array_keys($table->rows));

            $second->finish(3);
            $this->assertSame(['100:3'], array_keys($table->rows));

            $table->rows['100:3']['time'] = 0;
            $first->sweep();
            $this->assertGreaterThan(0, $table->rows['100:3']['time'], 'a sweep proves the worker is alive');
            $first->finish(3);
        });
    }

    public function test_no_timer_outlives_the_last_request(): void
    {
        $this->run_(function () {
            $before = iterator_count(\Swoole\Timer::list());
            $deadlines = $this->deadlines(new RecordingServer);
            $deadlines->start(1, new RecordingResponse, 11);
            $deadlines->start(2, new RecordingResponse, 12);
            $this->assertSame($before + 1, iterator_count(\Swoole\Timer::list()));

            $deadlines->finish(1);
            $this->assertSame($before + 1, iterator_count(\Swoole\Timer::list()));
            $deadlines->finish(2);
            $this->assertSame($before, iterator_count(\Swoole\Timer::list()));
        });
    }

    public function test_cancellation_is_opt_in(): void
    {
        foreach ([false, true] as $cancel) {
            $outcome = null;

            $this->run_(function () use ($cancel, &$outcome) {
                $deadlines = new RequestDeadlines(new RecordingServer, 0, 100, 5, 5000, null, $cancel);

                $cid = Coroutine::create(function () use ($deadlines, &$outcome) {
                    $deadlines->start(Coroutine::getCid(), new RecordingResponse, 11);

                    try {
                        Coroutine::sleep(0.05);
                        $outcome = 'completed';
                    } catch (\Throwable $e) {
                        $outcome = $e::class;
                    } finally {
                        $deadlines->finish(Coroutine::getCid());
                    }
                });

                $deadlines->sweep(microtime(true) + 60);
                Coroutine::join([$cid]);
            });

            $this->assertSame($cancel ? 'Swoole\Coroutine\CanceledException' : 'completed', $outcome);
        }
    }

    private function deadlines(RecordingServer $server, int $pid = 100, ?RecordingTable $table = null): RequestDeadlines
    {
        return new RequestDeadlines($server, 0, $pid, 5, 5000, $table);
    }

    private function run_(callable $test): void
    {
        $failure = null;

        \Swoole\Coroutine\run(function () use ($test, &$failure) {
            try {
                $test();
            } catch (\Throwable $e) {
                $failure = $e;
                \Swoole\Timer::clearAll();
            }
        });

        if ($failure !== null) {
            throw $failure;
        }
    }
}

class RecordingResponse
{
    public ?int $status = null;

    public int $ended = 0;

    public function isWritable(): bool
    {
        return $this->ended === 0;
    }

    public function status(int $status): void
    {
        $this->status = $status;
    }

    public function header(string $name, string $value): void {}

    public function end(string $content): void
    {
        $this->ended++;
    }
}

class RecordingServer
{
    public array $closed = [];

    public function close(int $fd): void
    {
        $this->closed[] = $fd;
    }
}

class RecordingTable
{
    public array $rows = [];

    public function set(string $key, array $row): bool
    {
        $this->rows[$key] = $row;

        return true;
    }

    public function del(string $key): void
    {
        unset($this->rows[$key]);
    }
}
