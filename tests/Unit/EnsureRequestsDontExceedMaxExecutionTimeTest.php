<?php

namespace Tests\Unit;

use ArrayIterator;
use IteratorAggregate;
use Laravel\Octane\Swoole\Actions\EnsureRequestsDontExceedMaxExecutionTime;
use Laravel\Octane\Swoole\SwooleExtension;
use PHPUnit\Framework\TestCase;
use Traversable;

class EnsureRequestsDontExceedMaxExecutionTimeTest extends TestCase
{
    public function test_rows_a_worker_stopped_refreshing_recycle_that_worker_once(): void
    {
        $table = new FakeTimerTable([
            '222:1' => ['worker_pid' => 222, 'time' => time() - 20, 'fd' => 9],
            '222:2' => ['worker_pid' => 222, 'time' => time() - 20, 'fd' => 10],
        ]);

        $action = $this->action($table, $extension = new RecordingSwooleExtension());
        $action();

        $this->assertSame([[222, SIGTERM]], $extension->signals);
        $this->assertSame(['222:1', '222:2'], $table->deletedIds);
    }

    public function test_signal_can_be_configured_to_sigkill(): void
    {
        $table = new FakeTimerTable(['223:1' => ['worker_pid' => 223, 'time' => time() - 20, 'fd' => 10]]);

        $action = $this->action($table, $extension = new RecordingSwooleExtension(), 'SIGKILL');
        $action();

        $this->assertSame([[223, SIGKILL]], $extension->signals);
    }

    public function test_an_overdue_request_is_left_to_its_worker_during_the_grace_period(): void
    {
        // Past the 5s budget but within the 10s grace: the worker's own sweep deals with it.
        $table = new FakeTimerTable(['333:7' => ['worker_pid' => 333, 'time' => time() - 12, 'fd' => 3]]);

        $action = $this->action($table, $extension = new RecordingSwooleExtension());
        $action();

        $this->assertSame([], $extension->signals);
        $this->assertSame([], $table->deletedIds);
    }

    public function test_a_dead_worker_is_cleaned_up_but_its_pid_is_not_signalled(): void
    {
        $table = new FakeTimerTable(['444:7' => ['worker_pid' => 444, 'time' => time() - 60, 'fd' => 3]]);

        $action = $this->action($table, $extension = new RecordingSwooleExtension());
        $action->running = false;
        $action();

        $this->assertSame([], $extension->signals);
        $this->assertSame(['444:7'], $table->deletedIds);
    }

    private function action(FakeTimerTable $table, RecordingSwooleExtension $extension, string $signal = 'SIGTERM'): TestableEnsureRequestsDontExceedMaxExecutionTime
    {
        return new TestableEnsureRequestsDontExceedMaxExecutionTime($extension, $table, 5, null, $signal, 10);
    }
}

class FakeTimerTable implements IteratorAggregate
{
    public array $deletedIds = [];

    /**
     * @param  array<string, array<string, int>>  $rows
     */
    public function __construct(private array $rows) {}

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->rows);
    }

    public function get(string $key, string $column)
    {
        return $this->rows[$key][$column] ?? null;
    }

    public function del(string $key): void
    {
        $this->deletedIds[] = $key;
        unset($this->rows[$key]);
    }
}

class RecordingSwooleExtension extends SwooleExtension
{
    /**
     * @var array<int, array<int, int>>
     */
    public array $signals = [];

    public function dispatchProcessSignal(int $pid, int $signal): bool
    {
        $this->signals[] = [$pid, $signal];

        return true;
    }
}

class TestableEnsureRequestsDontExceedMaxExecutionTime extends EnsureRequestsDontExceedMaxExecutionTime
{
    public bool $running = true;

    protected function workerIsRunning(int $pid): bool
    {
        return $this->running;
    }
}
