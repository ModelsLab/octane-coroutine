<?php

namespace Tests\Unit;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Octane\Swoole\Coroutine\WorkerLoad;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

class WorkerLoadTest extends TestCase
{
    public function test_a_late_check_is_logged_with_the_route_and_without_the_real_path(): void
    {
        $load = new FakeWorkerLoad(3);

        $load->start(1);
        $load->label(1, $this->request('/reset/secret-token', 'reset/{token}'));
        $load->start(2);
        $load->label(2, $this->request('/quick', 'quick'));
        $load->clock += 0.01;
        $load->finish(2);
        $load->clock += 1.04;
        $load->cpu += 1.0;
        $load->finish(1);
        $load->start(4);
        $load->check();

        $this->assertCount(1, $load->lines);
        $this->assertStringContainsString('Worker #3 responds late', $load->lines[0]);
        $this->assertStringContainsString('blocked for at least 800 ms (limit 500 ms, CPU 95%', $load->lines[0]);
        $this->assertStringContainsString('Open requests: 1, ended in that time: 2', $load->lines[0]);
        $this->assertStringContainsString('Possible cause: GET reset/{token} (1050 ms).', $load->lines[0]);
        $this->assertStringNotContainsString('secret-token', $load->lines[0]);
        $this->assertStringNotContainsString('quick', $load->lines[0]);
    }

    public function test_a_check_on_time_is_silent_and_the_limit_is_exact(): void
    {
        $load = new FakeWorkerLoad(0);
        $load->start(1);

        $load->clock += 0.250;
        $load->check();
        $load->clock += 0.749;
        $load->check();
        $this->assertSame([], $load->lines);

        $load->clock += 0.751;
        $load->check();
        $this->assertCount(1, $load->lines);
    }

    public function test_open_requests_are_candidates_shortest_first(): void
    {
        $load = new FakeWorkerLoad(0);

        foreach (range(1, 7) as $cid) {
            $load->start($cid);
            $load->label($cid, $this->request("/r{$cid}", "r{$cid}"));
            $load->clock += 0.01;
        }

        $load->start(8);
        $load->clock += 1;
        $load->check();

        preg_match_all('/GET (r\d)/', $load->lines[0], $routes);
        $this->assertSame(['r7', 'r6', 'r5', 'r4'], $routes[1]);
        $this->assertStringContainsString('unknown route (1000 ms), GET r7', $load->lines[0]);
    }

    public function test_many_short_requests_are_reported_as_too_much_work(): void
    {
        $load = new FakeWorkerLoad(0);

        foreach (range(1, 20) as $cid) {
            $load->start($cid);
            $load->clock += 0.05;
            $load->finish($cid);
        }

        $load->check();

        $this->assertStringContainsString('ended in that time: 20. No single request ran that long', $load->lines[0]);
    }

    public function test_it_logs_once_a_minute_and_counts_the_rest(): void
    {
        $load = new FakeWorkerLoad(0);
        $load->start(1);

        foreach ([1.0, 2.0, 1.5] as $gap) {
            $load->clock += $gap;
            $load->check();
        }

        $this->assertCount(1, $load->lines);

        $load->clock += 60;
        $load->check();

        $this->assertCount(2, $load->lines);
        $this->assertStringContainsString('Late checks since the last report: 3, worst 59750 ms', $load->lines[1]);
    }

    public function test_it_stops_when_no_request_is_open_and_starts_again(): void
    {
        $load = new FakeWorkerLoad(0);
        $load->start(1);
        $load->start(2);
        $this->assertSame(1, $load->armed, 'one timer for all requests');

        $load->finish(1);
        $load->finish(2);
        $load->finish(2);
        $load->check();
        $this->assertSame(1, $load->armed);

        $load->clock += 100;
        $load->start(3);
        $this->assertSame(2, $load->armed);
        $load->clock += 0.25;
        $load->check();
        $this->assertSame([], $load->lines, 'an idle time is not a delay');
        $this->assertSame(3, $load->armed);
    }

    public function test_zero_turns_it_off(): void
    {
        $load = new FakeWorkerLoad(0, 0);
        $load->start(1);
        $load->clock += 5;
        $load->finish(1);
        $load->check();

        $this->assertSame(0, $load->armed);
        $this->assertSame([], $load->lines);
    }

    /**
     * @requires extension swoole
     */
    public function test_a_blocking_call_in_a_real_event_loop_is_found(): void
    {
        $lines = [];
        $load = new WorkerLoad(5, 300, function (string $line) use (&$lines) {
            $lines[] = $line;
        });

        Coroutine\run(function () use ($load) {
            // A request that waits but yields: never a problem by itself.
            Coroutine::create(function () use ($load) {
                $load->start(Coroutine::getCid());
                Coroutine::sleep(0.9);
                $load->finish(Coroutine::getCid());
            });

            Coroutine::create(function () use ($load) {
                $load->start($cid = Coroutine::getCid());
                $load->label($cid, $this->request('/block', 'block'));
                Coroutine::sleep(0.01);
                $until = hrtime(true) + 7e8;
                while (hrtime(true) < $until) {
                }
                $load->finish($cid);
            });
        });

        $this->assertCount(1, $lines, implode("\n", $lines));
        $this->assertMatchesRegularExpression('/Possible cause: GET block \(7\d\d ms\)/', $lines[0]);
    }

    /**
     * @requires extension swoole
     */
    public function test_waiting_requests_do_not_make_a_warning(): void
    {
        $lines = [];
        $load = new WorkerLoad(5, 300, function (string $line) use (&$lines) {
            $lines[] = $line;
        });

        Coroutine\run(function () use ($load) {
            foreach (range(1, 50) as $_) {
                Coroutine::create(function () use ($load) {
                    $load->start(Coroutine::getCid());
                    Coroutine::sleep(0.6);
                    $load->finish(Coroutine::getCid());
                });
            }
        });

        $this->assertSame([], $lines);
    }

    private function request(string $path, string $uri): Request
    {
        $request = Request::create($path);
        $request->setRouteResolver(fn () => new Route('GET', $uri, fn () => null));

        return $request;
    }
}

class FakeWorkerLoad extends WorkerLoad
{
    public float $clock = 1000.0;

    public float $cpu = 0.0;

    public int $armed = 0;

    /** @var list<string> */
    public array $lines = [];

    public function __construct(int $workerId, int $warningMs = 500)
    {
        parent::__construct($workerId, $warningMs, function (string $line) {
            $this->lines[] = $line;
        });
    }

    protected function now(): float
    {
        return $this->clock;
    }

    protected function cpuSeconds(): float
    {
        return $this->cpu;
    }

    protected function schedule(int $ms, Closure $callback): bool
    {
        $this->armed++;

        return true;
    }
}
