<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Ryra\Core\Contracts\Pool\ConnectionFactory;

/**
 * Pool factory for database connections.
 */
class DatabaseConnectionFactory implements ConnectionFactory
{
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
    }

    public function getLastQueryTime(object $client): int
    {
        return $client instanceof Connection ? $client->getLastQueryTime() : 0;
    }
}
