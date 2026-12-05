<?php

namespace Laravel\Octane\Swoole\Redis;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Laravel\Octane\Swoole\Coroutine\Context;

/**
 * A phpredis connection whose socket may go back to the worker's Redis pool.
 *
 * Each borrow gets a new instance (a lease) around the pooled socket. It records what
 * makes the socket unsafe for the next request: a command that did not finish (its reply
 * can still be on the wire), and commands that change connection state which nothing
 * restores (subscriptions, WATCH, SELECT, MULTI sent raw, CLIENT, AUTH, HELLO, ...). When
 * the socket goes back, the lease loses it: anything that kept the lease past the end of
 * its request gets an error instead of a socket another request is using.
 *
 * When a clean lease is returned mid-request via CoroutineRedisManager::releaseConnections()
 * (for example before a long external wait while holding a Cache::lock()), the lease still
 * gives up its socket immediately so other coroutines can reuse it, and transparently
 * delegates subsequent calls from the same live request coroutine to that coroutine's
 * current connection (re-borrowing from the pool if needed). Once the request ends, or if
 * the lease had dirty connection state, it is sealed and throws.
 */
class PooledPhpRedisConnection extends PhpRedisConnection
{
    /**
     * Commands that leave state on the connection.
     *
     * @var list<string>
     */
    protected const STATEFUL_COMMANDS = [
        'auth', 'client', 'hello', 'monitor', 'psubscribe', 'punsubscribe', 'readonly',
        'readwrite', 'reset', 'select', 'setoption', 'ssubscribe', 'subscribe', 'sunsubscribe',
        'swapdb', 'unsubscribe', 'watch',
    ];

    /**
     * Commands that are only unsafe when sent raw, because phpredis does not track them.
     *
     * @var list<string>
     */
    protected const STATEFUL_RAW_COMMANDS = ['discard', 'exec', 'multi'];

    /**
     * Whether nothing has made the connection unsafe to share.
     *
     * @var bool
     */
    protected bool $reusable = true;

    /**
     * The number of commands that started but did not return.
     *
     * @var int
     */
    protected int $unfinishedCommands = 0;

    /**
     * Whether this lease has detached its underlying phpredis socket.
     *
     * @var bool
     */
    protected bool $detached = false;

    /**
     * Whether a clean lease released mid-request may delegate to the same live coroutine.
     *
     * @var bool
     */
    protected bool $reacquirable = false;

    /**
     * The connection name this lease was resolved for.
     *
     * @var string|null
     */
    protected ?string $connectionName = null;

    /**
     * The per-request token of the coroutine that borrowed this lease.
     *
     * @var int|null
     */
    protected ?int $requestToken = null;

    /**
     * Wrap a connection created by the framework connector.
     *
     * @param  \Illuminate\Redis\Connections\PhpRedisConnection  $connection
     * @return static
     */
    public static function fromConnection(PhpRedisConnection $connection): static
    {
        return new static($connection->client, $connection->connector, $connection->config);
    }

    /**
     * Associate this lease with the request coroutine that borrowed it.
     *
     * @param  string  $name
     * @param  int  $requestToken
     * @return void
     */
    public function bindToRequest(string $name, int $requestToken): void
    {
        $this->connectionName = $name;
        $this->requestToken = $requestToken;
    }

    /**
     * Get the underlying Redis client.
     *
     * @return mixed
     */
    public function client()
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->client();
        }

        return $this->client;
    }

    /**
     * Run a command against the Redis database.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return mixed
     */
    public function command($method, array $parameters = [])
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->command($method, $parameters);
        }

        $name = strtolower($method);

        if (in_array($name, static::STATEFUL_COMMANDS, true)) {
            $this->reusable = false;
        } elseif ($name === 'rawcommand') {
            $raw = is_string($parameters[0] ?? null) ? strtolower($parameters[0]) : '';

            if (in_array($raw, static::STATEFUL_COMMANDS, true) || in_array($raw, static::STATEFUL_RAW_COMMANDS, true)) {
                $this->reusable = false;
            }
        }

        $this->unfinishedCommands++;

        $result = parent::command($method, $parameters);

        $this->unfinishedCommands--;

        return $result;
    }

    /**
     * Scans all keys based on options.
     *
     * @param  mixed  $cursor
     * @param  array  $options
     * @return mixed
     */
    public function scan($cursor, $options = [])
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->scan($cursor, $options);
        }

        return parent::scan($cursor, $options);
    }

    /**
     * Scans the given set for all values based on options.
     *
     * @param  string  $key
     * @param  mixed  $cursor
     * @param  array  $options
     * @return mixed
     */
    public function zscan($key, $cursor, $options = [])
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->zscan($key, $cursor, $options);
        }

        return parent::zscan($key, $cursor, $options);
    }

    /**
     * Scans the given hash for all values based on options.
     *
     * @param  string  $key
     * @param  mixed  $cursor
     * @param  array  $options
     * @return mixed
     */
    public function hscan($key, $cursor, $options = [])
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->hscan($key, $cursor, $options);
        }

        return parent::hscan($key, $cursor, $options);
    }

    /**
     * Scans the given set for all values based on options.
     *
     * @param  string  $key
     * @param  mixed  $cursor
     * @param  array  $options
     * @return mixed
     */
    public function sscan($key, $cursor, $options = [])
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->sscan($key, $cursor, $options);
        }

        return parent::sscan($key, $cursor, $options);
    }

    /**
     * Subscribe to a set of given channels for messages.
     *
     * @param  array|string  $channels
     * @param  \Closure  $callback
     * @return void
     */
    public function subscribe($channels, Closure $callback)
    {
        if (($active = $this->activeConnection()) !== null) {
            $active->subscribe($channels, $callback);

            return;
        }

        $this->reusable = false;

        parent::subscribe($channels, $callback);
    }

    /**
     * Subscribe to a set of given channels with wildcards.
     *
     * @param  array|string  $channels
     * @param  \Closure  $callback
     * @return void
     */
    public function psubscribe($channels, Closure $callback)
    {
        if (($active = $this->activeConnection()) !== null) {
            $active->psubscribe($channels, $callback);

            return;
        }

        $this->reusable = false;

        parent::psubscribe($channels, $callback);
    }

    /**
     * Subscribe to a set of given channels with wildcards.
     *
     * @param  array|string  $channels
     * @param  \Closure  $callback
     * @param  string  $method
     * @return void
     */
    public function createSubscription($channels, Closure $callback, $method = 'subscribe')
    {
        if (($active = $this->activeConnection()) !== null) {
            $active->createSubscription($channels, $callback, $method);

            return;
        }

        $this->reusable = false;

        parent::createSubscription($channels, $callback, $method);
    }

    /**
     * Prepares the given values to be used with the `eval` command, including serialization and compression.
     *
     * @param  array<int|string,string>  $values
     * @return array<int|string,string>
     */
    public function pack(array $values): array
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->pack($values);
        }

        return parent::pack($values);
    }

    /**
     * Execute the given callback without serialization or compression when applicable.
     *
     * @param  callable  $callback
     * @return mixed
     */
    public function withoutSerializationOrCompression(callable $callback)
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->withoutSerializationOrCompression($callback);
        }

        return parent::withoutSerializationOrCompression($callback);
    }

    /**
     * Determine if serialization is enabled.
     *
     * @return bool
     */
    public function serialized(): bool
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->serialized();
        }

        return parent::serialized();
    }

    /**
     * Determine if compression is enabled.
     *
     * @return bool
     */
    public function compressed(): bool
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->compressed();
        }

        return parent::compressed();
    }

    /**
     * Determine if LZF compression is enabled.
     *
     * @return bool
     */
    public function lzfCompressed(): bool
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->lzfCompressed();
        }

        return parent::lzfCompressed();
    }

    /**
     * Determine if ZSTD compression is enabled.
     *
     * @return bool
     */
    public function zstdCompressed(): bool
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->zstdCompressed();
        }

        return parent::zstdCompressed();
    }

    /**
     * Determine if LZ4 compression is enabled.
     *
     * @return bool
     */
    public function lz4Compressed(): bool
    {
        if (($active = $this->activeConnection()) !== null) {
            return $active->lz4Compressed();
        }

        return parent::lz4Compressed();
    }

    /**
     * Disconnects from the Redis instance.
     *
     * @return void
     */
    public function disconnect()
    {
        $this->reusable = false;

        parent::disconnect();
    }

    /**
     * Determine whether the connection can be handed to another request.
     *
     * @return bool
     */
    public function canReturnToPool(): bool
    {
        return $this->reusable && $this->unfinishedCommands === 0;
    }

    /**
     * Get the callable that reconnects this connection.
     *
     * @return callable|null
     */
    public function connector(): ?callable
    {
        return $this->connector;
    }

    /**
     * Get the connection configuration.
     *
     * @return array
     */
    public function config(): array
    {
        return $this->config;
    }

    /**
     * Take the socket away from this lease; later use of the lease throws unless
     * it was released cleanly mid-request and the same live request coroutine
     * re-acquires through the manager.
     *
     * @param  bool  $allowSameRequestReacquire
     * @return mixed
     */
    public function detachClient(bool $allowSameRequestReacquire = false)
    {
        $client = $this->client;

        $this->client = new ReleasedRedisClient;
        $this->connector = null;
        $this->reusable = false;
        $this->detached = true;
        $this->reacquirable = $allowSameRequestReacquire;

        if (! $allowSameRequestReacquire) {
            $this->requestToken = null;
            $this->connectionName = null;
        }

        return $client;
    }

    /**
     * Resolve the current coroutine's active connection when this clean lease was
     * released mid-request and is still being used by the same live request.
     *
     * @return \Illuminate\Redis\Connections\PhpRedisConnection|null
     */
    protected function activeConnection(): ?PhpRedisConnection
    {
        if (! $this->detached
            || ! $this->reacquirable
            || $this->requestToken === null
            || $this->connectionName === null
            || ! Context::inCoroutine()) {
            return null;
        }

        $reacquirer = Context::get(CoroutineRedisManager::CONTEXT_REACQUIRER);

        if (! is_array($reacquirer) || ($reacquirer[0] ?? null) !== $this->requestToken) {
            return null;
        }

        $manager = $reacquirer[1] ?? null;

        if (! $manager instanceof CoroutineRedisManager) {
            return null;
        }

        $connection = $manager->connection($this->connectionName);

        if (! $connection instanceof PhpRedisConnection || $connection === $this) {
            return null;
        }

        return $connection;
    }
}
