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

            @posix_kill(-$this->pid, SIGKILL);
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

    /**
     * A process manager can signal the whole group. The workers then retire at
     * once, and Swoole no longer counts the requests that they still work on.
     */
    public function test_an_open_request_gets_its_response_when_every_process_gets_the_signal(): void
    {
        $this->waitUntilReady();
        $connection = $this->send('/?wait=1.5');
        usleep(300_000);

        $startedAt = microtime(true);
        posix_kill(-$this->pid, SIGTERM);

        $this->assertStringContainsString('200 OK', (string) stream_get_contents($connection));
        $this->assertStopsWithin(6.0, $startedAt);
    }

    public function test_a_request_in_a_worker_that_was_reloaded_gets_its_response(): void
    {
        $this->waitUntilReady();
        $connection = $this->send('/?wait=2.5');
        usleep(300_000);
        posix_kill($this->managerPid(), SIGUSR1);
        usleep(700_000);

        $startedAt = microtime(true);
        posix_kill($this->pid, SIGTERM);

        $this->assertStringContainsString('200 OK', (string) stream_get_contents($connection));
        $this->assertStopsWithin(6.0, $startedAt);
    }

    public function test_a_client_that_keeps_its_connection_does_not_hold_the_server(): void
    {
        $this->waitUntilReady();
        $connection = $this->send('/?wait=0.4', 'keep-alive');
        usleep(100_000);

        $startedAt = microtime(true);
        posix_kill($this->pid, SIGTERM);

        $answers = [];
        while (($head = $this->readAnswer($connection)) !== '') {
            $answers[] = $head;
            @fwrite($connection, "GET /?wait=0.4 HTTP/1.1\r\nHost: localhost\r\n\r\n");
        }

        $this->assertCount(1, $answers);
        $this->assertStringContainsStringIgnoringCase('Connection: close', $answers[0]);
        $this->assertStopsWithin(4.0, $startedAt);
    }

    public function test_a_large_response_is_complete_when_the_client_reads_it_slowly(): void
    {
        $this->waitUntilReady();
        $connection = $this->send('/?wait=0.5&bytes=1500000', 'keep-alive');
        usleep(200_000);
        posix_kill($this->pid, SIGTERM);

        $received = '';
        while (! feof($connection) && ($piece = fread($connection, 65536)) !== false && $piece !== '') {
            $received .= $piece;
            usleep(20_000);
        }

        $this->assertSame(1_500_004, strlen(explode("\r\n\r\n", $received, 2)[1] ?? ''));
    }

    private function assertStopsWithin(float $seconds, float $startedAt): void
    {
        while (pcntl_waitpid($this->pid, $status, WNOHANG) === 0) {
            if (microtime(true) - $startedAt > $seconds) {
                $this->fail("The server still runs after {$seconds} seconds.");
            }

            usleep(20_000);
        }

        $this->assertTrue(pcntl_wifexited($status), 'the server ends by itself');
    }

    /**
     * @param  resource  $connection
     */
    private function readAnswer($connection): string
    {
        $answer = '';

        while (! str_ends_with($answer, 'done') && ($piece = @fread($connection, 1024)) !== false && $piece !== '') {
            $answer .= $piece;
        }

        return $answer;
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
    private function send(string $path, string $connectionHeader = 'close')
    {
        $connection = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $code, $message, 5);

        if ($connection !== false) {
            stream_set_timeout($connection, 10);
            fwrite($connection, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: {$connectionHeader}\r\n\r\n");
        }

        return $connection;
    }
}
