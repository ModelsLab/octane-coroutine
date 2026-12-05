<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Swoole\Coroutine;

/**
 * Coroutine Context Manager
 * 
 * Pure Swoole implementation - NO Hyperf dependencies!
 * Ensures data isolation between concurrent coroutines.
 */
class Context
{
    /**
     * Global context for non-coroutine environments
     */
    private static array $globalContext = [];

    /**
     * Get data from coroutine context
     *
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            return static::$globalContext[$key] ?? $default;
        }

        return $context[$key] ?? $default;
    }

    /**
     * Set data in coroutine context
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    public static function set(string $key, $value): void
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            static::$globalContext[$key] = $value;

            return;
        }

        $context[$key] = $value;
    }

    /**
     * Check if key exists in context
     *
     * @param  string  $key
     * @return bool
     */
    public static function has(string $key): bool
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            return isset(static::$globalContext[$key]);
        }

        return isset($context[$key]);
    }

    /**
     * Remove a value from the context
     *
     * @param  string  $key
     * @return void
     */
    public static function delete(string $key): void
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            unset(static::$globalContext[$key]);

            return;
        }

        unset($context[$key]);
    }

    /**
     * Clear all context data for current coroutine
     *
     * @return void
     */
    public static function clear(): void
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            static::$globalContext = [];

            return;
        }

        if ($context instanceof \ArrayObject) {
            $context->exchangeArray([]);

            return;
        }

        foreach (array_keys(iterator_to_array($context)) as $key) {
            unset($context[$key]);
        }
    }

    /**
     * Get all context data for current coroutine
     *
     * @return array
     */
    public static function all(): array
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            return static::$globalContext;
        }

        return $context instanceof \ArrayObject
            ? $context->getArrayCopy()
            : iterator_to_array($context);
    }
    
    /**
     * Get current coroutine ID (for debugging)
     *
     * @return int -1 if not in coroutine
     */
    public static function id(): int
    {
        return Coroutine::getCid();
    }
    
    /**
     * Check if currently running in a coroutine
     *
     * @return bool
     */
    public static function inCoroutine(): bool
    {
        return Coroutine::getCid() > 0;
    }
}
