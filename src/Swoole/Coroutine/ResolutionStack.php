<?php

namespace Laravel\Octane\Swoole\Coroutine;

/**
 * What one coroutine is currently building.
 *
 * Laravel keeps these two stacks on the container. One container serves every
 * request of a worker here, and a constructor may suspend its coroutine, so on
 * a shared stack request A would pop, or read, what request B pushed.
 */
final class ResolutionStack
{
    public const CONTEXT_KEY = 'octane.resolution_stack';

    public array $buildStack = [];

    public array $with = [];
}
