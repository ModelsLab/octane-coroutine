<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Filesystem\Filesystem;

/**
 * The Blade compiler's filesystem in a worker, for the Laravel versions whose
 * compiler writes with put(). That empties the file first and yields before the
 * content is there, so another request that renders the same new view in that
 * moment reads an empty file and shows nothing in its place. Here a compiled
 * view appears at its path only when it is complete, as in later versions.
 */
class CompiledViewFiles extends Filesystem
{
    /**
     * @param  string  $path
     * @param  string  $contents
     * @param  bool  $lock
     * @return int|bool
     */
    public function put($path, $contents, $lock = false)
    {
        $this->replace($path, $contents);

        return strlen($contents);
    }
}
