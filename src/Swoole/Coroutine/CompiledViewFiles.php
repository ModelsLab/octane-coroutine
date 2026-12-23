<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Illuminate\Filesystem\Filesystem;

/**
 * The Blade compiler's filesystem in a request. Writing a file empties it first
 * and yields before the content is there, so another request that renders the
 * same new view in that moment reads an empty file and shows nothing in its
 * place. Here a compiled view appears at its path only when it is complete, and
 * an inline view is read only when it is complete.
 */
class CompiledViewFiles extends Filesystem
{
    /** How long to wait for another request to finish an inline view, in milliseconds. */
    private const WAIT_MS = 200;

    /**
     * Get the source of a view.
     *
     * Illuminate\View\Component writes an inline view to a file named after the
     * hash of its content, so an unfinished one is recognized by its name.
     *
     * @param  string  $path
     * @param  bool  $lock
     * @return string
     */
    public function get($path, $lock = false)
    {
        $contents = parent::get($path, $lock);

        if (! preg_match('#/([0-9a-f]{32})\.blade\.php$#', $path, $matches)) {
            return $contents;
        }

        for ($waited = 0; $waited < self::WAIT_MS && hash('xxh128', $contents) !== $matches[1]; $waited++) {
            usleep(1000);

            $contents = parent::get($path, $lock);
        }

        return $contents;
    }

    /**
     * Write a compiled view.
     *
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
