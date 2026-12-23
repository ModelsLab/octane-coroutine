<?php

namespace Laravel\Octane\Swoole;

use Laravel\Octane\Tables\TableFactory;
use Swoole\Atomic;
use Swoole\Table;

/**
 * Open requests of every worker, in memory that all processes of the server share.
 *
 * Swoole's own "concurrency" forgets the requests of a worker as soon as that
 * worker starts to retire, although the worker still finishes them. A stop that
 * reaches the workers directly (a signal to the process group), or one shortly
 * after a reload, would then look finished while requests are still open.
 */
class OpenRequests
{
    protected const MAX_WORKERS = 4096;

    public function __construct(protected Table $workers, protected Atomic $stopping) {}

    /**
     * Must run before the server starts: later, each process gets its own copy.
     */
    public static function create(): self
    {
        require_once __DIR__.'/../Tables/TableFactory.php';

        $workers = TableFactory::make(self::MAX_WORKERS);
        $workers->column('open', Table::TYPE_INT);
        $workers->create();

        return new self($workers, new Atomic(0));
    }

    public function started(): void
    {
        $this->workers->incr((string) getmypid(), 'open');
    }

    public function finished(): void
    {
        $this->workers->decr((string) getmypid(), 'open');
    }

    /**
     * Requests that a living worker still works on.
     */
    public function total(): int
    {
        $total = 0;

        foreach ($this->workers as $pid => $row) {
            if ($row['open'] > 0 && posix_kill((int) $pid, 0)) {
                $total += $row['open'];
            }
        }

        return $total;
    }

    /**
     * Drop the rows of workers that ended, before their process ids are used again.
     */
    public function forgetEndedWorkers(): void
    {
        $ended = [];

        foreach ($this->workers as $pid => $row) {
            if (! posix_kill((int) $pid, 0)) {
                $ended[] = (string) $pid;
            }
        }

        foreach ($ended as $pid) {
            $this->workers->del($pid);
        }
    }

    public function stop(): void
    {
        $this->stopping->set(1);
    }

    public function stopping(): bool
    {
        return $this->stopping->get() === 1;
    }
}
