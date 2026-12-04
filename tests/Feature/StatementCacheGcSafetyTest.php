<?php

namespace Tests\Feature;

use ArrayObject;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\View\Engines\EngineResolver;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Swoole\Coroutine\Context;
use Laravel\Octane\Swoole\Database\DatabaseManager;
use Laravel\Octane\Swoole\Database\DatabasePool;
use Laravel\Octane\Swoole\Database\MySqlStringBindingConnection;
use Laravel\Octane\Testing\Fakes\FakeClient;
use PDO;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Tests\TestCase;

class StatementCacheGcSafetyTest extends TestCase
{
    protected function makeCachedConnection(?PDO &$pdo = null): MySqlStringBindingConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('create table items (id integer primary key autoincrement, name text, qty integer)');
        $pdo->exec("insert into items (name, qty) values ('alpha', 1), ('beta', 2)");

        return new MySqlStringBindingConnection($pdo, 'db', '', ['driver' => 'mysql']);
    }

    public function test_cached_queries_keep_may_have_uncached_statements_false(): void
    {
        $connection = $this->makeCachedConnection();
        $connection->clearUncachedStatementsFlag();

        $this->assertFalse($connection->mayHaveUncachedStatements());

        $rows = $connection->select('select name, qty from items where qty >= ?', [1]);
        $this->assertCount(2, $rows);
        $this->assertFalse($connection->mayHaveUncachedStatements());

        $this->assertTrue($connection->insert('insert into items (name, qty) values (?, ?)', ['gamma', 3]));
        $this->assertSame('3', (string) $connection->getLastInsertId());
        $this->assertFalse($connection->mayHaveUncachedStatements());

        $this->assertSame(1, $connection->affectingStatement('update items set qty = ? where name = ?', [10, 'gamma']));
        $this->assertFalse($connection->mayHaveUncachedStatements());

        $this->assertTrue($connection->statement('delete from items where name = ?', ['gamma']));
        $this->assertFalse($connection->mayHaveUncachedStatements());
    }

    public function test_cursor_raw_pdo_disabled_cache_listener_and_exception_flip_flag_true(): void
    {
        // 1. cursor() creates an uncached PDOStatement yielded to caller code.
        $conn = $this->makeCachedConnection();
        $conn->clearUncachedStatementsFlag();
        iterator_to_array($conn->cursor('select name from items'));
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'cursor() must mark uncached statements.');

        // 2. Direct getPdo() / getReadPdo() access can prepare arbitrary statements.
        $conn->clearUncachedStatementsFlag();
        $conn->getPdo();
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'Direct getPdo() must mark uncached statements.');

        $conn->clearUncachedStatementsFlag();
        $conn->getReadPdo();
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'Direct getReadPdo() must mark uncached statements.');

        // 3. StatementPrepared listener can capture the PDOStatement.
        $conn = $this->makeCachedConnection();
        $events = new Dispatcher($this->app);
        $events->listen(StatementPrepared::class, static function (): void {});
        $conn->setEventDispatcher($events);
        $conn->clearUncachedStatementsFlag();
        $conn->select('select name from items');
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'StatementPrepared listener must mark uncached statements.');

        // 4. Query exception can retain PDOStatement in stack trace args.
        $conn = $this->makeCachedConnection();
        $conn->clearUncachedStatementsFlag();
        try {
            $conn->select('select * from nonexistent_table_xyz');
        } catch (\Throwable) {
            // Expected.
        }
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'Throwing during query execution must mark uncached statements.');

        // 5. flushStatementCache() drops previously cached statements.
        $conn = $this->makeCachedConnection();
        $conn->select('select name from items');
        $this->assertFalse($conn->mayHaveUncachedStatements());
        $conn->flushStatementCache();
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'Flushing a non-empty statement cache must mark uncached statements.');

        // 6. Disabled statement cache routes to parent uncached queries.
        config(['octane.mysql_statement_cache' => false]);
        $conn = $this->makeCachedConnection();
        $conn->clearUncachedStatementsFlag();
        $conn->select('select name from items');
        $this->assertTrue($conn->mayHaveUncachedStatements(), 'Disabled statement cache must mark uncached statements.');
    }

    /**
     * @requires extension swoole
     */
    public function test_database_pool_checkout_resets_uncached_statement_flag_after_release_reset(): void
    {
        if (! class_exists(Coroutine::class) || ! function_exists('Swoole\\Coroutine\\run')) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $factory = new class($this->app) extends ConnectionFactory {
            public function make(array $config, $name = null)
            {
                $pdo = new PDO('sqlite::memory:');
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->exec('create table items (id integer primary key autoincrement, name text)');

                return new MySqlStringBindingConnection($pdo, 'db', '', $config);
            }
        };

        $flags = [];

        \Swoole\Coroutine\run(function () use ($factory, &$flags) {
            $pool = new DatabasePool(
                ['min_connections' => 1, 'max_connections' => 2, 'heartbeat' => -1],
                ['driver' => 'mysql', 'database' => 'db'],
                'mysql',
                $factory
            );

            $conn = $pool->get();
            $flags['first_checkout'] = $conn->mayHaveUncachedStatements();
            $conn->getPdo();
            $flags['after_raw_pdo'] = $conn->mayHaveUncachedStatements();
            $pool->release($conn);

            $conn2 = $pool->get();
            $flags['second_checkout'] = $conn2->mayHaveUncachedStatements();
            $pool->release($conn2);
        });

        $this->assertFalse($flags['first_checkout']);
        $this->assertTrue($flags['after_raw_pdo']);
        $this->assertFalse($flags['second_checkout']);
    }

    /**
     * @requires extension swoole
     */
    public function test_worker_skips_gc_when_all_pooled_connections_only_ran_cached_queries(): void
    {
        if (! class_exists(Coroutine::class) || ! function_exists('Swoole\\Coroutine\\run')) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $events = new ArrayObject();
        $connection = $this->makeCachedConnection();
        $connection->clearUncachedStatementsFlag();
        $pool = new ReleaseOrderRecordingPool($events);

        $this->app['router']->get('/cached-only-gc-skip', function () use ($connection, $pool, $events) {
            Context::set('db.connection.mysql', $connection);
            Context::set('db.connection.mysql.pool', $pool);

            $connection->select('select name from items where qty >= ?', [1]);

            $probe = new ReleaseOrderDestructProbe($events);
            $probe->self = $probe;
            unset($probe);

            return response()->json(['ok' => true]);
        });

        $client = new FakeClient([]);
        $worker = $this->createWorker($client);
        $worker->boot();

        $gcRunsBefore = 0;
        $gcRunsAfter = 0;

        \Swoole\Coroutine\run(function () use ($worker, &$gcRunsBefore, &$gcRunsAfter) {
            Coroutine::create(function () use ($worker, &$gcRunsBefore, &$gcRunsAfter) {
                $gcRunsBefore = gc_status()['runs'];
                $request = Request::create('/cached-only-gc-skip', 'GET');
                $worker->handle($request, new RequestContext(['request' => $request]));
                $gcRunsAfter = gc_status()['runs'];
            });
        });

        $this->assertSame($gcRunsBefore, $gcRunsAfter, 'Worker must skip forced gc_collect_cycles() when every pooled connection only ran cached statements.');
        $this->assertSame(['release'], iterator_to_array($events));

        // Clean up the unreachable probe cycle now so later tests start clean.
        gc_collect_cycles();
    }

    /**
     * @requires extension swoole
     */
    public function test_worker_still_runs_gc_before_release_when_connection_used_cursor(): void
    {
        if (! class_exists(Coroutine::class) || ! function_exists('Swoole\\Coroutine\\run')) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $events = new ArrayObject();
        $connection = $this->makeCachedConnection();
        $connection->clearUncachedStatementsFlag();
        $pool = new ReleaseOrderRecordingPool($events);

        $this->app['router']->get('/uncached-cursor-gc-runs', function () use ($connection, $pool, $events) {
            Context::set('db.connection.mysql', $connection);
            Context::set('db.connection.mysql.pool', $pool);

            iterator_to_array($connection->cursor('select name from items'));

            $probe = new ReleaseOrderDestructProbe($events);
            $probe->self = $probe;
            unset($probe);

            return response()->json(['ok' => true]);
        });

        $client = new FakeClient([]);
        $worker = $this->createWorker($client);
        $worker->boot();

        \Swoole\Coroutine\run(function () use ($worker) {
            Coroutine::create(function () use ($worker) {
                $request = Request::create('/uncached-cursor-gc-runs', 'GET');
                $worker->handle($request, new RequestContext(['request' => $request]));
            });
        });

        $this->assertSame(
            ['destruct', 'release'],
            iterator_to_array($events),
            'When a pooled connection runs cursor(), cycle garbage must still be collected before release.'
        );
    }

    /**
     * @requires extension swoole
     */
    public function test_concurrent_requests_with_skipped_gc_have_zero_session_config_or_pool_leaks(): void
    {
        if (! class_exists(Coroutine::class) || ! function_exists('Swoole\\Coroutine\\run')) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $this->app['config']->set('database.default', 'mysql');
        $this->app['config']->set('database.connections.mysql', [
            'driver' => 'mysql',
            'database' => 'test',
            'pool' => [
                'min_connections' => 2,
                'max_connections' => 8,
                'heartbeat' => -1,
            ],
        ]);

        $factory = new class($this->app) extends ConnectionFactory {
            public function make(array $config, $name = null)
            {
                $pdo = new PDO('sqlite::memory:');
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->exec('create table items (id integer primary key autoincrement, name text)');
                $pdo->exec("insert into items (name) values ('alpha')");

                return new MySqlStringBindingConnection($pdo, 'test', '', $config);
            }
        };

        $dbManager = new DatabaseManager($this->app, $factory);
        $this->app->instance('db.factory', $factory);
        $this->app->instance('db', $dbManager);

        $this->app['router']->get('/concurrent-gc-skip-check', function (Request $request) {
            $id = (string) $request->header('X-Req-Id', '');

            app()->instance('req.identity', $id);
            config(['req.identity' => $id]);

            $session = session();
            $session->setId(str_pad(substr(md5($id), 0, 40), 40, '0'));
            $session->start();
            $session->put('identity', $id);
            $session->save();

            $rows = app('db')->connection('mysql')->select('select name from items where id = ?', [1]);

            // Create request-local non-DB cycle to verify isolation does not depend on forced GC.
            $cycleA = new \stdClass();
            $cycleB = new \stdClass();
            $cycleA->ref = $cycleB;
            $cycleB->ref = $cycleA;
            unset($cycleA, $cycleB);

            Coroutine::sleep(0.005);

            return response()->json([
                'id' => $id,
                'instance' => app('req.identity'),
                'config' => config('req.identity'),
                'session' => $session->get('identity'),
                'db_name' => $rows[0]->name ?? null,
            ]);
        });

        $client = new FakeClient([]);
        $worker = $this->createWorker($client);
        $worker->boot();

        $total = 24;
        $contextsEmpty = [];

        \Swoole\Coroutine\run(function () use ($worker, $total, &$contextsEmpty) {
            $done = new Channel($total);

            for ($i = 0; $i < $total; $i++) {
                Coroutine::create(function () use ($worker, $i, $done, &$contextsEmpty) {
                    $req = Request::create('/concurrent-gc-skip-check', 'GET', [], [], [], ['HTTP_X_REQ_ID' => "user_{$i}"]);
                    $worker->handle($req, new RequestContext(['request' => $req]));
                    $contextsEmpty[] = Context::all() === [];
                    $done->push(true);
                });
            }

            for ($i = 0; $i < $total; $i++) {
                $done->pop();
            }
        });

        $this->assertCount($total, $client->responses);
        $this->assertSame(array_fill(0, $total, true), $contextsEmpty);

        foreach ($client->responses as $response) {
            $payload = json_decode((string) $response->getContent(), true);
            $this->assertIsArray($payload);
            $this->assertSame($payload['id'], $payload['instance']);
            $this->assertSame($payload['id'], $payload['config']);
            $this->assertSame($payload['id'], $payload['session']);
            $this->assertSame('alpha', $payload['db_name']);
        }

        $stats = $dbManager->poolStats()['mysql'];
        $this->assertSame($stats['current_connections'], $stats['available_connections']);
    }

    /**
     * @requires extension swoole
     */
    public function test_worker_only_forgets_view_engines_when_coroutine_resolved_view(): void
    {
        if (! class_exists(Coroutine::class) || ! function_exists('Swoole\\Coroutine\\run')) {
            $this->markTestSkipped('Swoole coroutine support is required.');
        }

        $forgotten = new ArrayObject();
        $spyResolver = new class($forgotten) extends EngineResolver {
            public function __construct(private ArrayObject $forgotten) {}

            public function forget($engine)
            {
                $this->forgotten[] = $engine;
                parent::forget($engine);
            }
        };

        $this->app->instance('view.engine.resolver', $spyResolver);
        $this->app->make('view.engine.resolver');

        $this->app['router']->get('/no-view-route', fn () => new \Illuminate\Http\Response('{"ok":true}', 200, ['Content-Type' => 'application/json']));
        $this->app['router']->get('/with-view-route', function () {
            app('view');

            return new \Illuminate\Http\Response('ok', 200);
        });

        $client = new FakeClient([]);
        $worker = $this->createWorker($client);
        $worker->boot();

        \Swoole\Coroutine\run(function () use ($worker) {
            $req1 = Request::create('/no-view-route', 'GET');
            $worker->handle($req1, new RequestContext(['request' => $req1]));
        });

        $this->assertSame([], iterator_to_array($forgotten), 'API route that never resolved view must not forget view engines.');

        \Swoole\Coroutine\run(function () use ($worker) {
            $req2 = Request::create('/with-view-route', 'GET');
            $worker->handle($req2, new RequestContext(['request' => $req2]));
        });

        $this->assertSame(['blade', 'php'], iterator_to_array($forgotten), 'Route that resolved view must forget blade and php engines.');
    }
}
