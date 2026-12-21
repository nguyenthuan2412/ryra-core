<?php

namespace Ryra\Core\Coroutine;

use Ryra\Core\Coroutine\Exception\BatchException;
use Ryra\Core\Coroutine\Exception\RunningInNonCoroutineException;
use Ryra\Core\Coroutine\Exception\CoroutineDestroyedException;
use Ryra\Core\Coroutine\Exception\RuntimeException;
use Ryra\Core\Coroutine\Exception\TimeoutException;
use Ryra\Core\ErrorHandler\Exception\DumperException;
use Ryra\Core\Context\Context;
use Ryra\Core\Log\Log;
use Swoole\Coroutine as SwooleCo;
use Swoole\Coroutine\WaitGroup;
use Ryra\Core\App;
use Throwable;

class Coroutine
{
    /**
     * @var callable
     */
    private $callable;

    private ?int $id = null;

    /** Removes the context of a coroutine that ends; one closure for all of them. */
    private static ?\Closure $cleanup = null;

    /**
     * A coroutine that runs in the background: nobody can catch its exception.
     */
    public function __construct(callable $callable)
    {
        $this->callable = $callable;
    }

    public static function create(callable $callable, mixed ...$data): static
    {
        $coroutine = new static($callable);
        $coroutine->execute(...$data);
        return $coroutine;
    }

    /**
     * Run the tasks at the same time and return their results, with the keys and in the order of the tasks.
     *
     * @param float $timeout Seconds, -1 waits for ever. Tasks still running then go on in the background.
     *
     * @throws BatchException When a task failed or did not finish in time; it holds the other results
     */
    public static function batch(array $tasks, float $timeout = -1): array
    {
        $wg = new WaitGroup(count($tasks));
        // Filled in advance, the results keep the order of the tasks.
        $results = array_fill_keys(array_keys($tasks), null);
        $exceptions = [];
        $done = [];

        foreach ($tasks as $id => $task) {
            SwooleCo::create(static function () use ($wg, &$results, &$exceptions, &$done, $id, $task) {
                self::enter();

                try {
                    $results[$id] = $task();
                } catch (Throwable $th) {
                    $exceptions[$id] = $th;
                } finally {
                    $done[$id] = true;
                    $wg->done();
                }
            });
        }

        if ($wg->wait($timeout)) {
            if ($exceptions !== []) {
                static::throwIfFailed($exceptions, $results);
            }

            return $results;
        }

        // Copies: a task that ends later must not change what is reported.
        $values = $results;
        $failures = $exceptions;

        foreach ($tasks as $id => $task) {
            if (!isset($done[$id])) {
                $failures[$id] = new TimeoutException("Task [$id] did not finish within {$timeout}s.");
            }
        }

        static::throwIfFailed($failures, $values);
    }

    /**
     * Run $fn in $numberCoroutine coroutines at the same time and wait for all of them.
     *
     * @throws BatchException When some of them failed, keyed by their number from 0
     */
    public static function parallel(int $numberCoroutine, callable $fn): void
    {
        $count = max(0, $numberCoroutine);
        $wg = new WaitGroup($count);
        $exceptions = [];

        for ($index = 0; $index < $count; $index++) {
            SwooleCo::create(static function () use ($fn, $wg, $index, &$exceptions) {
                self::enter();

                try {
                    $fn();
                } catch (Throwable $th) {
                    $exceptions[$index] = $th;
                } finally {
                    $wg->done();
                }
            });
        }

        $wg->wait();

        if ($exceptions !== []) {
            ksort($exceptions);
            static::throwIfFailed($exceptions, []);
        }
    }

    /**
     * @param array<int|string, Throwable> $exceptions
     */
    protected static function throwIfFailed(array $exceptions, array $results): never
    {
        foreach ($exceptions as $exception) {
            // dd() in a task shows its dump.
            if ($exception instanceof DumperException) {
                throw $exception;
            }
        }

        throw new BatchException($exceptions, $results);
    }

    public function execute(mixed ...$data): static
    {
        $callable = $this->callable;

        $id = SwooleCo::create(static function (mixed ...$args) use ($callable): void {
            self::enter();

            try {
                $callable(...$args);
            } catch (Throwable $throwable) {
                // Uncaught, it would stop the whole process (every request of a worker).
                static::report($throwable);
            }
        }, ...$data);

        if ($id === false) {
            throw new RuntimeException('The coroutine could not be created (see max_coroutine).');
        }

        $this->id = $id;

        return $this;
    }

    public function getId(): int
    {
        if (is_null($this->id)) {
            throw new RuntimeException('The coroutine has not been executed.');
        }
        return $this->id;
    }

    public static function id(): int
    {
        return SwooleCo::getCid();
    }

    public static function pid(?int $id = null): int
    {
        if ($id !== null) {
            $cid = SwooleCo::getPcid($id);
            if ($cid === false) {
                throw new CoroutineDestroyedException(sprintf('Coroutine #%d has been destroyed.', $id));
            }
        } else {
            $cid = SwooleCo::getPcid();
        }
        if ($cid === false) {
            throw new RunningInNonCoroutineException('Non-Coroutine environment don\'t has parent coroutine id.');
        }
        return max(0, $cid);
    }

    public static function set(array $config): void
    {
        SwooleCo::set($config);
    }

    public static function defer(callable $callable): void
    {
        SwooleCo::defer($callable);
    }

    /**
     * Yield the current coroutine.
     */
    public static function yield(): mixed
    {
        return SwooleCo::yield();
    }

    /**
     * Resume the coroutine by coroutine Id.
     */
    public static function resumeById(int $id): mixed
    {
        return SwooleCo::resume($id);
    }

    /**
     * Get the coroutine stats.
     */
    public static function stats(): array
    {
        return SwooleCo::stats();
    }

    /**
     * Whether the coroutine is running; without an id, whether the code runs in a coroutine.
     */
    public static function exists(?int $id = null): bool
    {
        return $id === null ? SwooleCo::getCid() > 0 : SwooleCo::exists($id);
    }

    /**
     * Log an exception that nobody can catch; never throws itself.
     */
    protected static function report(Throwable $throwable): void
    {
        try {
            Log::error($throwable);
        } catch (Throwable) {
            error_log((string) $throwable);
        }
    }

    /**
     * Give the new coroutine a copy of its parent's context, removed when it ends.
     */
    private static function enter(): void
    {
        $parent = SwooleCo::getPcid();

        // A coroutine started outside of one (-1) has nothing to copy.
        if ($parent > 0) {
            $id = SwooleCo::getCid();
            Context::copy($parent, $id);
            App::getInstance()->copyScopedInstances($parent, $id);
        }

        SwooleCo::defer(self::$cleanup ??= static function (): void {
            Context::delete();
            App::getInstance()->forgetScopedInstances();
        });
    }
}