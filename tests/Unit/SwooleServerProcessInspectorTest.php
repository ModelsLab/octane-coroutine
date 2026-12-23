<?php

namespace Tests\Unit;

use Laravel\Octane\Exec;
use Laravel\Octane\Swoole\ServerProcessInspector;
use Laravel\Octane\Swoole\ServerStateFile;
use Laravel\Octane\Swoole\SignalDispatcher;
use Laravel\Octane\Swoole\SwooleExtension;
use PHPUnit\Framework\TestCase;

class SwooleServerProcessInspectorTest extends TestCase
{
    public function test_stop_server_signals_only_the_master_when_it_stops_the_others(): void
    {
        $stateFile = $this->stateFile(100, 200);
        $dispatcher = new RecordingSignalDispatcher();
        $dispatcher->running = [100 => true, 200 => true, 201 => true, 202 => true];
        $dispatcher->stopAllWith = 100;

        $inspector = new ServerProcessInspector(
            $dispatcher,
            $stateFile,
            new FakeExec(['201', '202']),
            1,
        );

        $this->assertTrue($inspector->stopServer());
        $this->assertSame([[100, SIGTERM]], $dispatcher->signals);
    }

    public function test_stop_server_signals_the_rest_when_the_master_is_gone(): void
    {
        $stateFile = $this->stateFile(100, 200);
        $dispatcher = new RecordingSignalDispatcher();
        $dispatcher->running = [200 => true, 201 => true];
        $dispatcher->stopAfterSignal = SIGTERM;

        $inspector = new ServerProcessInspector($dispatcher, $stateFile, new FakeExec(['201']), 1);

        $this->assertTrue($inspector->stopServer());
        $this->assertSame([[200, SIGTERM], [201, SIGTERM]], $dispatcher->signals);
    }

    public function test_stop_server_only_uses_sigkill_after_grace_period_expires(): void
    {
        $stateFile = $this->stateFile(100, 200);
        $dispatcher = new RecordingSignalDispatcher();
        $dispatcher->running = [100 => true, 200 => true, 201 => true];

        $inspector = new ServerProcessInspector(
            $dispatcher,
            $stateFile,
            new FakeExec(['201']),
            0,
        );

        $this->assertTrue($inspector->stopServer());
        $this->assertSame([
            [100, SIGTERM],
            [100, SIGINT],
            [200, SIGTERM],
            [201, SIGTERM],
            [100, SIGKILL],
            [200, SIGKILL],
            [201, SIGKILL],
        ], $dispatcher->signals);
    }

    /**
     * @requires extension pcntl
     */
    public function test_a_child_that_ended_does_not_hold_up_the_stop(): void
    {
        // The parent does not collect it, so signal 0 still reaches it.
        if (($pid = pcntl_fork()) === 0) {
            time_nanosleep(0, 200_000_000);
            posix_kill(posix_getpid(), SIGKILL);
        }

        $inspector = new ServerProcessInspector(
            new SignalDispatcher(new SwooleExtension), $this->stateFile($pid, 0), new FakeExec([]), 5,
        );

        $startedAt = microtime(true);
        $this->assertTrue($inspector->stopServer());
        $this->assertLessThan(3, microtime(true) - $startedAt);
    }

    public function test_stop_server_delegates_to_starter_process_when_it_owns_master(): void
    {
        $stateFile = $this->stateFile(100, 200, ['starterProcessId' => 999]);
        $dispatcher = new DelegatingSignalDispatcher();
        $dispatcher->running = [100 => true, 200 => true, 201 => true, 999 => true];

        $inspector = new ServerProcessInspector(
            $dispatcher,
            $stateFile,
            new FakeExecByCommand([
                'ps -o ppid= -p 100' => ['999'],
                'pgrep -P 200' => ['201'],
            ]),
            1,
        );

        $this->assertTrue($inspector->stopServer());
        $this->assertSame([
            [999, SIGTERM],
        ], $dispatcher->signals);
    }

    private function stateFile(int $masterProcessId, int $managerProcessId, array $state = []): ServerStateFile
    {
        $path = tempnam(sys_get_temp_dir(), 'octane-state-');
        file_put_contents($path, json_encode([
            'masterProcessId' => $masterProcessId,
            'managerProcessId' => $managerProcessId,
            'state' => $state,
        ]));

        return new ServerStateFile($path);
    }
}

class RecordingSignalDispatcher extends SignalDispatcher
{
    public array $signals = [];

    public array $running = [];

    public ?int $stopAfterSignal = null;

    /** The process that stops every other one when it gets a signal. */
    public ?int $stopAllWith = null;

    public function __construct()
    {
        parent::__construct(new SwooleExtension());
    }

    public function canCommunicateWith(int $processId): bool
    {
        return $this->running[$processId] ?? false;
    }

    public function signal(int $processId, int $signal): bool
    {
        if ($signal === 0) {
            return $this->canCommunicateWith($processId);
        }

        $this->signals[] = [$processId, $signal];

        if ($this->stopAllWith === $processId) {
            $this->running = [];
        }

        if ($this->stopAfterSignal === $signal) {
            $this->running[$processId] = false;
        }

        return true;
    }
}

class FakeExec extends Exec
{
    public function __construct(private array $output)
    {
    }

    public function run($command)
    {
        return $this->output;
    }
}

class FakeExecByCommand extends Exec
{
    public function __construct(private array $outputByCommand)
    {
    }

    public function run($command)
    {
        return $this->outputByCommand[$command] ?? [];
    }
}

class DelegatingSignalDispatcher extends RecordingSignalDispatcher
{
    public function signal(int $processId, int $signal): bool
    {
        $result = parent::signal($processId, $signal);

        if ($processId === 999 && $signal === SIGTERM) {
            $this->running[100] = false;
            $this->running[200] = false;
            $this->running[201] = false;
        }

        return $result;
    }
}
