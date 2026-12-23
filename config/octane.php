<?php

use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickReceived;
use Laravel\Octane\Events\TickTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Events\WorkerStarting;
use Laravel\Octane\Events\WorkerStopping;
use Laravel\Octane\Listeners\CloseMonologHandlers;
use Laravel\Octane\Listeners\CollectGarbage;
use Laravel\Octane\Listeners\DisconnectFromDatabases;
use Laravel\Octane\Listeners\EnsureUploadedFilesAreValid;
use Laravel\Octane\Listeners\EnsureUploadedFilesCanBeMoved;
use Laravel\Octane\Listeners\FlushOnce;
use Laravel\Octane\Listeners\FlushTemporaryContainerInstances;
use Laravel\Octane\Listeners\FlushUploadedFiles;
use Laravel\Octane\Listeners\ReportException;
use Laravel\Octane\Listeners\StopWorkerIfNecessary;
use Laravel\Octane\Octane;

return [

    /*
    |--------------------------------------------------------------------------
    | MySQL Integer Bindings as Strings
    |--------------------------------------------------------------------------
    |
    | MySQL 9.0.x re-prepares statements on every execute that carries an
    | integer-typed parameter (mysqlnd silently retries: two extra round
    | trips per int-bound query). Binding integers as strings avoids it with
    | identical plans and results.
    |
    */

    'mysql_string_bindings' => env('OCTANE_MYSQL_STRING_BINDINGS', true),

    /*
    |--------------------------------------------------------------------------
    | MySQL Prepared-Statement Cache
    |--------------------------------------------------------------------------
    |
    | Reuse prepared statements per pooled connection (LRU, keyed by SQL).
    | Saves one COM_STMT_PREPARE round trip plus parse work on every
    | repeated query. Flushed automatically when the underlying PDO is
    | swapped. Watch Prepared_stmt_count server-side when raising the size.
    |
    */

    'mysql_statement_cache' => env('OCTANE_MYSQL_STMT_CACHE', true),

    'mysql_statement_cache_size' => env('OCTANE_MYSQL_STMT_CACHE_SIZE', 64),


    /*
    |--------------------------------------------------------------------------
    | Octane Server
    |--------------------------------------------------------------------------
    |
    | This value determines the default "server" that will be used by Octane
    | when starting, restarting, or stopping your server via the CLI. You
    | are free to change this to the supported server of your choosing.
    |
    | Supported: "roadrunner", "swoole", "frankenphp"
    |
    */

    'server' => env('OCTANE_SERVER', 'roadrunner'),

    /*
    |--------------------------------------------------------------------------
    | Force HTTPS
    |--------------------------------------------------------------------------
    |
    | When this configuration value is set to "true", Octane will inform the
    | framework that all absolute links must be generated using the HTTPS
    | protocol. Otherwise your links may be generated using plain HTTP.
    |
    */

    'https' => env('OCTANE_HTTPS', false),

    /*
    |--------------------------------------------------------------------------
    | Octane Listeners
    |--------------------------------------------------------------------------
    |
    | All of the event listeners for Octane's events are defined below. These
    | listeners are responsible for resetting your application's state for
    | the next request. You may even add your own listeners to the list.
    |
    */

    'listeners' => [
        WorkerStarting::class => [
            EnsureUploadedFilesAreValid::class,
            EnsureUploadedFilesCanBeMoved::class,
        ],

        RequestReceived::class => [
            ...Octane::prepareApplicationForNextOperation(),
            ...Octane::prepareApplicationForNextRequest(),
            //
        ],

        RequestHandled::class => [
            //
        ],

        RequestTerminated::class => [
            // FlushUploadedFiles::class,
        ],

        TaskReceived::class => [
            ...Octane::prepareApplicationForNextOperation(),
            //
        ],

        TaskTerminated::class => [
            //
        ],

        TickReceived::class => [
            ...Octane::prepareApplicationForNextOperation(),
            //
        ],

        TickTerminated::class => [
            //
        ],

        OperationTerminated::class => [
            FlushOnce::class,
            FlushTemporaryContainerInstances::class,
            // DisconnectFromDatabases::class,
            // CollectGarbage::class,
        ],

        WorkerErrorOccurred::class => [
            ReportException::class,
            StopWorkerIfNecessary::class,
        ],

        WorkerStopping::class => [
            CloseMonologHandlers::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Warm / Flush Bindings
    |--------------------------------------------------------------------------
    |
    | The bindings listed below will either be pre-warmed when a worker boots
    | or they will be flushed before every new request. Flushing a binding
    | will force the container to resolve that binding again when asked.
    |
    */

    'warm' => [
        ...Octane::defaultServicesToWarm(),
    ],

    'flush' => [
        //
    ],

    /*
    |--------------------------------------------------------------------------
    | Octane Swoole Tables
    |--------------------------------------------------------------------------
    |
    | While using Swoole, you may define additional tables as required by the
    | application. These tables can be used to store data that needs to be
    | quickly accessed by other workers on the particular Swoole server.
    |
    */

    'tables' => [
        'example:1000' => [
            'name' => 'string:1000',
            'votes' => 'int',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Octane Swoole Cache Table
    |--------------------------------------------------------------------------
    |
    | While using Swoole, you may leverage the Octane cache, which is powered
    | by a Swoole table. You may set the maximum number of rows as well as
    | the number of bytes per row using the configuration options below.
    |
    */

    'cache' => [
        'rows' => 1000,
        'bytes' => 10000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Octane Swoole Configuration
    |--------------------------------------------------------------------------
    |
    | While using Swoole, you may define additional configuration options as
    | required by the application. These options can be used to configure
    | the Swoole server and its workers.
    |
    */

    'swoole' => [
        /*
        |--------------------------------------------------------------------------
        | Request Timeout Sweep Interval
        |--------------------------------------------------------------------------
        |
        | How often (ms) the server scans in-flight requests for ones that
        | exceeded max_execution_time. Coarser is cheaper: a request can
        | overrun its budget by at most one interval. Clamped to >= 1000.
        |
        */

        'timeout_sweep_interval_ms' => env('OCTANE_TIMEOUT_SWEEP_INTERVAL_MS', 5000),


        /*
        |--------------------------------------------------------------------------
        | Database Connection Safety Buffer
        |--------------------------------------------------------------------------
        |
        | HTTP workers run in pool-free coroutine mode. The legacy
        | "swoole.pool" namespace remains only for a startup warning that
        | compares configured DB pool minimums against MySQL max_connections
        | across all Swoole workers.
        |
        */
        'pool' => [
            'db_max_connections_buffer' => env('OCTANE_POOL_DB_MAX_CONNECTIONS_BUFFER', 10),
        ],

        /*
        |--------------------------------------------------------------------------
        | Tick Timer (Disabled by Default for Performance)
        |--------------------------------------------------------------------------
        |
        | Octane can dispatch "tick" events to task workers every second. However,
        | this requires task workers to be enabled and causes periodic CPU usage
        | even with no traffic. Following Hyperf/Swoole best practices, tick is
        | disabled by default. Only enable if you have listeners for TickReceived
        | or TickTerminated events that need to run on a schedule.
        |
        | IMPORTANT: If you enable tick, ensure task workers are also enabled via
        | the --task-workers option (e.g., --task-workers=1 or --task-workers=2).
        | Using auto will create CPU_COUNT task workers which is excessive.
        |
        */

        'tick' => env('OCTANE_TICK', false),

        /*
        |--------------------------------------------------------------------------
        | Worker Recycling Grace
        |--------------------------------------------------------------------------
        |
        | Swoole adds a random value from 0 to this number to max_request so
        | workers do not all recycle at the same request count under bursts.
        |
        */

        'max_request_grace' => env('OCTANE_MAX_REQUEST_GRACE', null),

        /*
        |--------------------------------------------------------------------------
        | Graceful Shutdown Timeout
        |--------------------------------------------------------------------------
        |
        | The maximum number of seconds to wait for active coroutines to complete
        | when a worker is stopping. If this timeout is reached, the worker
        | will force exit even if coroutines are still running.
        |
        */
        
        'shutdown_timeout' => env('OCTANE_SHUTDOWN_TIMEOUT', 30),

        /*
        |--------------------------------------------------------------------------
        | Request Timeout Fallback Signal
        |--------------------------------------------------------------------------
        |
        | Every worker ends its own overdue requests. When a worker's event loop
        | is blocked it cannot, so the master answers those clients and sends the
        | worker this signal. SIGTERM lets Swoole recycle the worker gracefully
        | once it is unblocked; only SIGKILL ends a worker in an endless loop.
        |
        */

        'timeout_fallback_signal' => env('OCTANE_TIMEOUT_FALLBACK_SIGNAL', 'SIGTERM'),

        /*
        |--------------------------------------------------------------------------
        | Cancel Timed Out Requests
        |--------------------------------------------------------------------------
        |
        | A request that exceeds max_execution_time always gets a 408. By default
        | its code still runs to the end, so work that was already paid for (an
        | upstream API call, a queued write) is recorded. Enable this to throw a
        | Swoole\Coroutine\CanceledException into the request instead.
        |
        */

        'cancel_timed_out_requests' => env('OCTANE_CANCEL_TIMED_OUT_REQUESTS', false),

        /*
        |--------------------------------------------------------------------------
        | Late Worker Warning
        |--------------------------------------------------------------------------
        |
        | All requests of a worker share one event loop. When something blocks it
        | for this many milliseconds, the worker logs a warning with the open
        | requests and the routes that can be the cause, at most once a minute.
        | Set this to 0 to turn the warning off.
        |
        */

        'load_warning_ms' => env('OCTANE_LOAD_WARNING_MS', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watching
    |--------------------------------------------------------------------------
    |
    | The following list of files and directories will be watched when using
    | the --watch option offered by Octane. If any of the directories and
    | files are changed, Octane will automatically reload your workers.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        '.env',
    ],

    /*
    |--------------------------------------------------------------------------
    | Garbage Collection Threshold
    |--------------------------------------------------------------------------
    |
    | When executing long-lived PHP scripts such as Octane, memory can build
    | up before being cleared by PHP. You can force Octane to run garbage
    | collection if your application consumes this amount of megabytes.
    |
    */

    'garbage' => 50,

    /*
    |--------------------------------------------------------------------------
    | Max Timer Table Size
    |--------------------------------------------------------------------------
    |
    | When max_execution_time is enabled, Octane stores per-request timing
    | data in a Swoole table. This controls that table's row count. Set to
    | null to let Octane auto-calculate based on worker count.
    |
    */

    'max_timer_table_size' => env('OCTANE_MAX_TIMER_TABLE_SIZE', null),

    /*
    |--------------------------------------------------------------------------
    | Maximum Execution Time
    |--------------------------------------------------------------------------
    |
    | The following setting configures the maximum execution time for requests
    | being handled by Octane. You may set this value to 0 to indicate that
    | there isn't a specific time limit on Octane request execution time.
    |
    | With Swoole, the limit applies until a response starts. A streamed
    | response is then only ended after this many seconds without a chunk.
    |
    */

    'max_execution_time' => env('OCTANE_MAX_EXECUTION_TIME', 30),

];
