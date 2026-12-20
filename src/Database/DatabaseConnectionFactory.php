<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Ryra\Core\Contracts\Pool\ConnectionFactory;

/**
 * Pool factory for database connections.
 */
class DatabaseConnectionFactory implements ConnectionFactory
{
    /** When the server last closed a connection of this pool. */
    private int $lostTime = 0;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
    }

    public function create(): object
    {
        return new Connection($this->config);
    }

    public function destroy(object $client): void
    {
        if ($client instanceof Connection) {
            $client->disconnect();
        }
    }

    public function ping(object $client): bool
    {
        return $client instanceof Connection && $client->ping();
    }

    public function reset(object $client): void
    {
        if (!$client instanceof Connection) {
            return;
        }

        while ($client->transactionLevel() > 0) {
            $client->rollBack();
        }

        $this->lostTime = max($this->lostTime, $client->getLostTime());
    }

    public function getLastQueryTime(object $client): int
    {
        $time = $client instanceof Connection ? $client->getLastQueryTime() : 0;

        // A restarted server closed the other connections too: 0 makes the pool
        // check those that were not used since.
        return $time > $this->lostTime ? $time : 0;
    }
}
