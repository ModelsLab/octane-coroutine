<?php

namespace Tests\Unit;

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\TaskQueue;
use GuzzleHttp\Promise\Utils;
use Laravel\Octane\Swoole\Coroutine\CoroutineGuzzleTaskQueue;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

class CoroutineGuzzleTaskQueueTest extends TestCase
{
    private $previousQueue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousQueue = Utils::queue();
    }

    protected function tearDown(): void
    {
        Utils::queue($this->previousQueue);
        parent::tearDown();
    }

    public function test_install_replaces_global_guzzle_queue_and_is_idempotent(): void
    {
        Utils::queue(new TaskQueue(false));

        $this->assertTrue(CoroutineGuzzleTaskQueue::install());
        $installed = Utils::queue();
        $this->assertInstanceOf(CoroutineGuzzleTaskQueue::class, $installed);

        $this->assertTrue(CoroutineGuzzleTaskQueue::install());
        $this->assertSame($installed, Utils::queue());
    }

    public function test_executes_tasks_outside_coroutine_context(): void
    {
        CoroutineGuzzleTaskQueue::install();

        $ran = false;
        Utils::queue()->add(function () use (&$ran): void {
            $ran = true;
        });

        $this->assertFalse(Utils::queue()->isEmpty());
        Utils::queue()->run();
        $this->assertTrue($ran);
        $this->assertTrue(Utils::queue()->isEmpty());
    }

    public function test_isolates_task_queues_across_concurrent_swoole_coroutines(): void
    {
        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required for coroutine isolation test.');
        }

        CoroutineGuzzleTaskQueue::install();

        $results = [];

        \Swoole\Coroutine\run(function () use (&$results): void {
            $aQueued = new Channel(1);
            $bRan = new Channel(1);

            Coroutine::create(function () use ($aQueued, $bRan, &$results): void {
                $cidA = Coroutine::getCid();
                $executedInCid = null;

                Utils::queue()->add(function () use (&$executedInCid): void {
                    $executedInCid = Coroutine::getCid();
                });

                $aQueued->push(true);
                // Yield while coroutine B runs its own queue.
                $bRan->pop();

                // Coroutine A's task must still be pending and must execute in coroutine A.
                $results['a_still_pending_after_b'] = ! Utils::queue()->isEmpty();
                Utils::queue()->run();
                $results['a_executed_in_own_cid'] = ($executedInCid === $cidA);
                $results['a_empty_after_run'] = Utils::queue()->isEmpty();
            });

            Coroutine::create(function () use ($aQueued, $bRan, &$results): void {
                $aQueued->pop();

                $results['b_initially_empty'] = Utils::queue()->isEmpty();

                $bTaskRan = false;
                Utils::queue()->add(function () use (&$bTaskRan): void {
                    $bTaskRan = true;
                });
                Utils::queue()->run();

                $results['b_task_ran'] = $bTaskRan;
                $bRan->push(true);
            });
        });

        $this->assertTrue($results['b_initially_empty']);
        $this->assertTrue($results['b_task_ran']);
        $this->assertTrue($results['a_still_pending_after_b']);
        $this->assertTrue($results['a_executed_in_own_cid']);
        $this->assertTrue($results['a_empty_after_run']);
    }

    public function test_concurrent_promise_waits_do_not_cross_settle(): void
    {
        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required for coroutine isolation test.');
        }

        CoroutineGuzzleTaskQueue::install();

        $errors = [];
        $values = [];

        \Swoole\Coroutine\run(function () use (&$errors, &$values): void {
            $done = new Channel(10);

            for ($i = 0; $i < 10; $i++) {
                Coroutine::create(function () use ($i, $done, &$errors, &$values): void {
                    try {
                        $promise = new Promise(function () use (&$promise, $i): void {
                            Coroutine::sleep(0.005);
                            $promise->resolve("ok-{$i}");
                        });
                        $chained = $promise->then(fn (string $v): string => strtoupper($v));
                        $values[$i] = $chained->wait();
                    } catch (\Throwable $e) {
                        $errors[$i] = $e->getMessage();
                    } finally {
                        $done->push(true);
                    }
                });
            }

            for ($i = 0; $i < 10; $i++) {
                $done->pop();
            }
        });

        $this->assertSame([], $errors);
        $this->assertCount(10, $values);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame("OK-{$i}", $values[$i]);
        }
    }
}
