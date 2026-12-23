<?php

/**
 * A server with the same lifecycle handlers and the same kind of timers as
 * bin/swoole-server, without an application.
 *
 * php stop-server.php <port> <state file>
 */

use Laravel\Octane\Swoole\Coroutine\Monitor;
use Laravel\Octane\Swoole\Handlers\OnBeforeShutdown;
use Laravel\Octane\Swoole\Handlers\OnWorkerExit;
use Laravel\Octane\Swoole\OpenRequests;
use Swoole\Coroutine;
use Swoole\Http\Server;
use Swoole\Timer;

require __DIR__.'/../../vendor/autoload.php';

[, $port, $stateFile] = $argv;

// Its own process group, as under a process manager.
posix_setsid();

$openRequests = OpenRequests::create();

$server = new Server('127.0.0.1', (int) $port, SWOOLE_PROCESS);
$server->set([
    'worker_num' => 2,
    'task_worker_num' => 1,
    'enable_coroutine' => true,
    'hook_flags' => SWOOLE_HOOK_ALL,
    'reload_async' => true,
    'max_wait_time' => 30,
    'log_level' => SWOOLE_LOG_ERROR,
]);

$server->on('start', function (Server $server) use ($stateFile) {
    Timer::tick(5000, fn () => null);
    file_put_contents($stateFile, json_encode([
        'masterProcessId' => $server->master_pid,
        'managerProcessId' => $server->manager_pid,
        'state' => [],
    ]));
});
$server->on('workerstart', fn (Server $server) => $server->taskworker ? null : Timer::tick(1000, fn () => null));
$server->on('beforeshutdown', fn (Server $server) => (new OnBeforeShutdown($openRequests, 30))($server));
$server->on('workerexit', fn () => (new OnWorkerExit)());
$server->on('task', fn () => null);
$server->on('request', function ($request, $response) use ($server, $openRequests) {
    $openRequests->started();
    Monitor::registerRequestCoroutine($cid = Coroutine::getCid());
    Coroutine::sleep((float) ($request->get['wait'] ?? 0.001));
    // The same order as SwooleClient::respond().
    if ($closes = $openRequests->stopping()) {
        $response->header('Connection', 'close');
    }
    $response->end(str_repeat('x', (int) ($request->get['bytes'] ?? 0)).'done');
    if ($closes) {
        $server->close($request->fd);
    }
    Monitor::unregisterRequestCoroutine($cid);
    $openRequests->finished();
});
$server->start();
