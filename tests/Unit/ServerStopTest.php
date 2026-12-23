<?php

namespace Tests\Unit;

use Laravel\Octane\Exec;
use Laravel\Octane\Swoole\ServerProcessInspector;
use Laravel\Octane\Swoole\ServerStateFile;
use Laravel\Octane\Swoole\SignalDispatcher;
use Laravel\Octane\Swoole\SwooleExtension;
use PHPUnit\Framework\TestCase;
use Swoole\Runtime;

/**
 * Stops a real server the way "octane:stop" does.
 */
class ServerStopTest extends TestCase
{
    private int $port;

    private int $pid = 0;

    private string $stateFile;

    private int $hookFlags = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('swoole') || ! extension_loaded('pcntl')) {
            $this->markTestSkipped('Swoole and pcntl are required.');
        }

        // An earlier test can leave the hooks on, and they need a coroutine.
        $this->hookFlags = Runtime::getHookFlags();
        Runtime::setHookFlags(0);

        $this->port = random_int(20000, 40000);
        $this->stateFile = tempnam(sys_get_temp_dir(), 'octane-stop-');
        file_put_contents($this->stateFile, '');

        if (($this->pid = pcntl_fork()) === 0) {
            pcntl_exec(PHP_BINARY, [__DIR__.'/../Fixtures/stop-server.php', (string) $this->port, $this->stateFile]);
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    protected function tearDown(): void
    {
        if ($this->pid > 0) {
            foreach ((new ServerStateFile($this->stateFile))->read() as $pid) {
                is_int($pid) && $pid > 0 && @posix_kill($pid, SIGKILL);
            }

            @posix_kill($this->pid, SIGKILL);
            pcntl_waitpid($this->pid, $status, WNOHANG);
            unlink($this->stateFile);
            Runtime::setHookFlags($this->hookFlags);
        }

        parent::tearDown();
    }

    public function test_an_open_request_gets_its_response_and_the_server_stops_soon_after(): void
    {
        $this->waitUntilReady();
        $workers = array_map('intval', (new Exec)->run('pgrep -P '.$this->managerPid()));
        $this->assertCount(3, $workers);

        $connection = $this->send('/?wait=1.5');
        usleep(300_000);

        $startedAt = microtime(true);
        (new ServerProcessInspector(
            new SignalDispatcher(new SwooleExtension), new ServerStateFile($this->stateFile), new Exec, 15,
        ))->stopServer();
        $seconds = microtime(true) - $startedAt;

        $this->assertStringContainsString('200 OK', (string) stream_get_contents($connection), 'the open request keeps its connection');
        $this->assertGreaterThan(1.0, $seconds);
        $this->assertLessThan(6.0, $seconds, 'no timer may hold the server');
        $this->assertSame([], array_filter($workers, fn (int $pid) => posix_kill($pid, 0)));
    }

    private function waitUntilReady(): void
    {
        for ($i = 0; $i < 100; $i++) {
            if ($this->managerPid() > 0 && ($connection = $this->send('/')) && str_contains((string) stream_get_contents($connection), '200 OK')) {
                return;
            }

            usleep(50_000);
        }

        $this->fail('The server did not start.');
    }

    private function managerPid(): int
    {
        return (int) ((new ServerStateFile($this->stateFile))->read()['managerProcessId'] ?? 0);
    }

    /**
     * @return resource|false
     */
    private function send(string $path)
    {
        $connection = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $code, $message, 5);

        if ($connection !== false) {
            stream_set_timeout($connection, 10);
            fwrite($connection, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        }

        return $connection;
    }
}
