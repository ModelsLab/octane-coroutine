<?php

namespace Laravel\Octane\Swoole\Coroutine;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use ReflectionClass;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * The worker's Blade compiler, compiling one view at a time.
 *
 * BladeCompiler keeps the view it is compiling in $path. compile() sets the
 * path, reads the source file and writes to getCompiledPath($this->path). The
 * read is a hooked file call, so the coroutine yields in between, and a request
 * that compiled another view meanwhile moved the path: one view's compiled PHP
 * was written into the other view's file, where it stayed. Raw blocks, footers
 * and switch and forelse counters are kept on the compiler in the same way.
 *
 * The compiler stays one object per worker, because packages keep a reference
 * to it from boot (Livewire's directives read getPath() from theirs). Rendering
 * a compiled view does not come here, so only new views wait for each other.
 */
class CoroutineBladeCompiler extends BladeCompiler
{
    /**
     * How long one compile can take before the others stop waiting for it and use
     * a copy of the compiler. A coroutine that waits for its child in the middle
     * of a compile would block the child forever otherwise.
     */
    protected static float $waitSeconds = 5.0;

    /** Holds one item while nothing is being compiled. */
    private ?Channel $free = null;

    /** The coroutine that compiles now. */
    private ?int $owner = null;

    /** The number of finished compiles. */
    private int $finished = 0;

    /** @var array<int, string> The echo format of each coroutine that renders a mail. */
    private array $echoFormats = [];

    /**
     * Use this compiler in the application. Call it before the providers are
     * registered, so that everything that asks for the compiler gets this one.
     */
    public static function install(Application $app): void
    {
        $app->extend('blade.compiler', static fn (object $compiler): object => self::from($compiler));
    }

    /**
     * Take over the state of the framework's compiler. An app's own compiler
     * class is left as it is.
     */
    private static function from(object $compiler): object
    {
        if ($compiler::class !== BladeCompiler::class) {
            return $compiler;
        }

        $instance = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();

        Closure::bind(function () use ($instance): void {
            foreach (get_object_vars($this) as $property => $value) {
                $instance->{$property} = $value;
            }
        }, $compiler, BladeCompiler::class)();

        if ($instance->files::class === Filesystem::class) {
            $instance->files = new CompiledViewFiles;
        }

        return $instance;
    }

    /**
     * Compile the view at the given path.
     *
     * @param  string|null  $path
     * @return void
     */
    public function compile($path = null)
    {
        $path = $path ?: $this->getPath();

        $this->alone(static function (self $compiler, bool $waited) use ($path): void {
            // The requests that wait often need the same view: compile it once.
            if (! $waited || $compiler->isExpired($path)) {
                $compiler->compileFile($path);
            }
        });
    }

    /**
     * Compile the given Blade template contents.
     *
     * @param  string  $value
     * @return string
     */
    public function compileString($value)
    {
        return $this->alone(static fn (self $compiler) => $compiler->compileContents($value));
    }

    /**
     * Render with another echo format, as mails do.
     *
     * The framework changes the format on the compiler until the callback ends.
     * Another request that renders in that time used it too.
     *
     * @param  string  $format
     * @return string
     */
    public function usingEchoFormat($format, callable $callback)
    {
        $coroutine = Coroutine::getCid();

        if ($coroutine < 0) {
            return parent::usingEchoFormat($format, $callback);
        }

        $previous = $this->echoFormats[$coroutine] ?? null;
        $this->echoFormats[$coroutine] = $format;

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                unset($this->echoFormats[$coroutine]);
            } else {
                $this->echoFormats[$coroutine] = $previous;
            }
        }
    }

    /**
     * Get the path to the compiled version of a view.
     *
     * @param  string  $path
     * @return string
     */
    public function getCompiledPath($path)
    {
        return $this->withOwnEchoFormat(fn () => parent::getCompiledPath($path));
    }

    /**
     * Compile the "regular" echo statements.
     *
     * @param  string  $value
     * @return string
     */
    protected function compileRegularEchos($value)
    {
        return $this->withOwnEchoFormat(fn () => parent::compileRegularEchos($value));
    }

    public function __clone()
    {
        $this->free = null;
        $this->owner = null;
    }

    /**
     * Run the callback, which must not yield, with this coroutine's echo format.
     */
    private function withOwnEchoFormat(Closure $callback): mixed
    {
        if ($this->echoFormats === [] || ! isset($this->echoFormats[$coroutine = Coroutine::getCid()])) {
            return $callback();
        }

        $shared = $this->echoFormat;
        $this->echoFormat = $this->echoFormats[$coroutine];

        try {
            return $callback();
        } finally {
            $this->echoFormat = $shared;
        }
    }

    /**
     * Run the callback while no other coroutine compiles.
     *
     * @param  Closure(self, bool): mixed  $compile  gets the compiler to use, and whether it had to wait
     */
    private function alone(Closure $compile): mixed
    {
        $coroutine = Coroutine::getCid();

        if ($coroutine < 0 || $coroutine === $this->owner) {
            return $compile($this, false);
        }

        if ($this->free === null) {
            $this->free = new Channel(1);
            $this->free->push(true);
        }

        $waits = $this->free->isEmpty();

        do {
            $finished = $this->finished;
            $isFree = $this->free->pop(static::$waitSeconds);
        } while (! $isFree && $finished !== $this->finished);

        if (! $isFree) {
            return $compile(clone $this, true);
        }

        $this->owner = $coroutine;

        try {
            return $compile($this, $waits);
        } finally {
            $this->owner = null;
            $this->finished++;
            $this->free->push(true);
        }
    }

    /**
     * @param  string|null  $path
     */
    private function compileFile($path): void
    {
        $now = time();
        $modified = $path && $this->files->exists($path) ? $this->files->lastModified($path) : $now;

        parent::compile($path);

        // A source that changed in this second can change again in it.
        if ($modified < $now) {
            $this->markCompiled($this->getCompiledPath($path), $modified);
        }
    }

    /**
     * Make an unchanged compiled file one second newer than its source.
     *
     * A view counts as expired while its compiled file is not newer than its
     * source, and the framework does not write an unchanged file again. An inline
     * view gets both files in the same second, so each request compiled it. A
     * later change of the source is still newer than the compiled file.
     */
    private function markCompiled(string $compiled, int $modified): void
    {
        if (! $this->files->exists($compiled) || $this->files->lastModified($compiled) > $modified) {
            return;
        }

        $contents = @file_get_contents($compiled);

        if ($contents === false || $contents === '') {
            return;
        }

        // Not touch() on the file itself: that makes an empty file when the views
        // are cleared at the same time.
        $copy = $compiled.'.'.bin2hex(random_bytes(4));
        $this->files->replace($copy, $contents);
        @touch($copy, $modified + 1) && @rename($copy, $compiled);
    }

    /**
     * @param  string  $value
     * @return string
     */
    private function compileContents($value)
    {
        return parent::compileString($value);
    }
}
