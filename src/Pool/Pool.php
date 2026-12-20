<?php

namespace Ryra\Core\Pool;

use Ryra\Core\Contracts\Pool\ConnectionFactory;
use Ryra\Core\Contracts\Pool\PoolOption;
use Ryra\Core\Coroutine\Channel;
use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Coroutine\Timer;
use Ryra\Core\Log\Log;
use RuntimeException;
use Throwable;
use WeakMap;
use WeakReference;

class Pool implements \Ryra\Core\Contracts\Pool\Pool
{
    /** Idle connections, or FREE_SLOT to wake a coroutine that waits for one. */
    protected Channel $channel;

    protected const bool FREE_SLOT = true;

    /** Connections that exist or are being created, idle and borrowed. */
    protected int $currentConnections = 0;

    /** @var WeakMap<object, bool> Connections of this pool; true while borrowed */
    protected WeakMap $borrowed;

    protected int $timerId = 0;

    protected bool $beating = false;

    /** Connections that fill() is creating. */
    protected int $coming = 0;

    protected bool $closed = false;

    protected int $maxConnections;

    protected int $minConnections;

    public function __construct(
        protected ConnectionFactory $factory,
        protected PoolOption $option
    )
    {
        $this->maxConnections = $option->getMaxConnections();
        $this->minConnections = min($option->getMinConnections(), $this->maxConnections);
        $this->channel = new Channel($this->maxConnections);
        $this->borrowed = new WeakMap();

        if ($this->option->getHeartbeat() > 0) {
            $this->heartbeat();
        }

        if (Coroutine::id() > 0) {
            // In the background: waiting here would let another coroutine register the same pool again.
            \Swoole\Coroutine::create(fn () => $this->fill());
        }
    }

    public function get(): object
    {
        $timeout = $this->option->getWaitTimeout();
        $deadline = microtime(true) + $timeout;

        while (!$this->closed) {
            if ($this->channel->length() === 0 && $this->hasFreeSlot() && !$this->isOneComing()) {
                return $this->borrow($this->create());
            }

            // A timeout of 0 or less waits for ever.
            $connection = $this->channel->pop($timeout > 0 ? max(0.001, $deadline - microtime(true)) : -1);

            if ($connection === false && !$this->closed) {
                if ($this->hasFreeSlot()) {
                    return $this->borrow($this->create());
                }

                throw new RuntimeException('Connection pool exhausted. Cannot establish new connection before wait_timeout.');
            }

            if (is_object($connection)) {
                if ($this->isUsable($connection)) {
                    return $this->borrow($connection);
                }

                $this->discard($connection);
            }
        }

        throw new RuntimeException('Connection pool is closed.');
    }

    public function release(object $connection): void
    {
        $borrowed = $this->borrowed[$connection] ?? null;

        if ($borrowed === false) {
            // Released twice: two coroutines would share it.
            return;
        }

        if ($borrowed === null) {
            // From another pool, for example one that had the same name.
            $this->destroy($connection);
            return;
        }

        $this->borrowed[$connection] = false;

        try {
            $this->factory->reset($connection);
        } catch (Throwable $throwable) {
            $this->discard($connection);
            $this->report($throwable);
            return;
        }

        $this->giveBack($connection);
    }

    public function getConnectionsInChannel(): int
    {
        return $this->channel->length();
    }

    public function getCurrentConnections(): int
    {
        return $this->currentConnections;
    }

    /**
     * Close the idle connections above the minimum.
     */
    public function flush(): void
    {
        // Ignore connections queued during flushing.
        for ($idle = $this->channel->length(); $idle > 0 && $this->currentConnections > $this->minConnections; $idle--) {
            $this->discard($this->channel->pop(0.001));
        }
    }

    /**
     * Close the pool: idle connections now, borrowed ones when they are released.
     */
    public function close(): void
    {
        $this->closed = true;

        if ($this->timerId) {
            Timer::clear($this->timerId);
            $this->timerId = 0;
        }

        // Swoole channels can only be read inside a coroutine. Outside one, the connections
        // are closed by PHP together with the pool.
        if (Coroutine::id() > 0) {
            while ($this->channel->length() > 0) {
                $this->discard($this->channel->pop(0.001));
            }
        }

        $this->channel->close();
    }

    protected function hasFreeSlot(): bool
    {
        return $this->currentConnections < $this->maxConnections;
    }

    /**
     * fill() is about to add a connection that no other coroutine waits for.
     */
    protected function isOneComing(): bool
    {
        return $this->coming > 0 && Coroutine::id() > 0 && $this->coming > $this->channel->stats()['consumer_num'];
    }

    protected function borrow(object $connection): object
    {
        $this->borrowed[$connection] = true;

        return $connection;
    }

    /**
     * Create a connection. Its slot is taken before, because create() lets other coroutines run.
     *
     * @param bool $spare Nobody has asked for it yet, so a coroutine in get() may wait for it
     */
    protected function create(bool $spare = false): object
    {
        ++$this->currentConnections;
        $this->coming += (int) $spare;

        try {
            try {
                $connection = $this->factory->create();
            } finally {
                $this->coming -= (int) $spare;
            }
        } catch (Throwable $throwable) {
            $this->freeSlot();
            throw $throwable;
        }

        $this->borrowed[$connection] = false;

        return $connection;
    }

    /**
     * Create the minimum number of connections.
     */
    protected function fill(): void
    {
        try {
            while (!$this->closed && $this->currentConnections < $this->minConnections) {
                $this->giveBack($this->create(true));
            }
        } catch (Throwable $throwable) {
            // get() will try again, and report the error to its caller.
            $this->report($throwable);
        }
    }

    protected function giveBack(object $connection): void
    {
        if ($this->closed || Coroutine::id() <= 0 || !$this->channel->push($connection, 0.001)) {
            $this->discard($connection);
        }
    }

    /**
     * A connection that has been idle for too long may have been closed by the server.
     */
    protected function isUsable(object $connection): bool
    {
        // Options that only implement the contract do not have this setting.
        $validate = !$this->option instanceof \Ryra\Core\Pool\PoolOption || $this->option->getValidateOnBorrow();

        if (!$validate || !$this->isExpired($connection)) {
            return true;
        }

        return $this->ping($connection);
    }

    protected function isExpired(object $connection): bool
    {
        return time() - $this->factory->getLastQueryTime($connection) > $this->option->getMaxIdleTime();
    }

    protected function ping(object $connection): bool
    {
        try {
            return $this->factory->ping($connection);
        } catch (Throwable $throwable) {
            $this->report($throwable);
            return false;
        }
    }

    /**
     * Throws away a connection removed from the channel and returns its slot to the pool.
     */
    protected function discard(mixed $connection): void
    {
        if (!is_object($connection)) {
            return;
        }

        $this->destroy($connection);
        $this->freeSlot();
    }

    protected function destroy(object $connection): void
    {
        try {
            $this->factory->destroy($connection);
        } catch (Throwable $throwable) {
            $this->report($throwable);
        }
    }

    /**
     * Runs in timers and background coroutines, where an exception would stop the worker.
     */
    protected function report(Throwable $throwable): void
    {
        try {
            Log::error((string) $throwable);
        } catch (Throwable) {
            error_log((string) $throwable);
        }
    }

    /**
     * A coroutine may wait for a connection to come back: tell it that it can create one.
     */
    protected function freeSlot(): void
    {
        --$this->currentConnections;

        if (!$this->closed && Coroutine::id() > 0 && $this->channel->stats()['consumer_num'] > 0) {
            $this->channel->push(self::FREE_SLOT, 0.001);
        }
    }

    /**
     * Check and refresh the connections at every interval.
     */
    protected function heartbeat(): void
    {
        // The timer must not keep a forgotten pool alive.
        $pool = WeakReference::create($this);

        $this->timerId = Timer::interval(
            static fn () => $pool->get()?->beat(),
            max(1, (int) ($this->option->getHeartbeat() * 1000)),
        );
    }

    protected function beat(): void
    {
        // ping() may take longer than the interval.
        if ($this->beating) {
            return;
        }

        $this->beating = true;

        try {
            for ($idle = $this->channel->length(); $idle > 0; $idle--) {
                $connection = $this->channel->pop(0.001);

                if (!is_object($connection)) {
                    break;
                }

                if (!$this->isExpired($connection) && $this->ping($connection)) {
                    $this->giveBack($connection);
                } else {
                    $this->discard($connection);
                }
            }

            $this->fill();
        } finally {
            $this->beating = false;
        }
    }

    public function __destruct()
    {
        if ($this->timerId) {
            Timer::clear($this->timerId);
        }
    }
}
