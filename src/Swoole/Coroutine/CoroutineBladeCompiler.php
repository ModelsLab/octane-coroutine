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
 * a compiled view does not come here, so nothing waits after the first render.
 */
class CoroutineBladeCompiler extends BladeCompiler
{
    /**
     * How long to wait for the view another coroutine is compiling. After that
     * a copy of the compiler is used, so that a coroutine that waits for its
     * child in the middle of a compile cannot block the child forever.
     */
    protected static float $waitSeconds = 5.0;

    /** Holds one item while nothing is being compiled. */
    private ?Channel $free = null;

    /** The coroutine that compiles now. */
    private ?int $owner = null;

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

        $state = Closure::bind(fn (): array => get_object_vars($this), $compiler, BladeCompiler::class)();
        $instance = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();

        foreach ($state as $property => $value) {
            $instance->{$property} = $value;
        }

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

        $this->alone(static fn (self $compiler) => $compiler->compileFile($path));
    }

    /**
     * Compile the given Blade template contents.
     *
     * @param  string  $value
     * @return string
     */
    public function compileString($value)
    {
        return $this->alone(static fn (self $compiler): string => $compiler->compileContents($value));
    }

    public function __clone()
    {
        $this->free = null;
        $this->owner = null;
    }

    /**
     * Run the callback while no other coroutine compiles.
     *
     * @param  Closure(self): mixed  $compile
     */
    private function alone(Closure $compile): mixed
    {
        $coroutine = Coroutine::getCid();

        if ($coroutine < 0 || $coroutine === $this->owner) {
            return $compile($this);
        }

        if ($this->free === null) {
            $this->free = new Channel(1);
            $this->free->push(true);
        }

        if ($this->free->pop(static::$waitSeconds) === false) {
            return $compile(clone $this);
        }

        $this->owner = $coroutine;

        try {
            return $compile($this);
        } finally {
            $this->owner = null;
            $this->free->push(true);
        }
    }

    private function compileFile(?string $path): void
    {
        parent::compile($path);
    }

    private function compileContents(string $value): string
    {
        return parent::compileString($value);
    }
}
