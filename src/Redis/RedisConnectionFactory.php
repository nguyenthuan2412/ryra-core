<?php

namespace Ryra\Core\Redis;

use Ryra\Core\Redis\Connections\Connection;
use Ryra\Core\Redis\Connectors\ConnectorInterface;

class RedisConnectionFactory implements \Ryra\Core\Contracts\Pool\ConnectionFactory
{
    public function __construct(
        protected ConnectorInterface $connector,
        protected array $config
    ) {}

    /**
     * Create a new Redis connection.
     */
    public function create(): Connection
    {
        return $this->connector->connect($this->config);
    }

    /**
     * Cancel connection.
     */
    public function destroy(object $client): void
    {
        if ($client instanceof Connection) {
            $client->disconnect();
        }
    }

    /**
     * Check if the connection is still alive.
     */
    public function ping(object $client): bool
    {
        if ($client instanceof Connection) {
            return $client->ping();
        }
        return false;
    }

    /**
     * Reset connection state.
     */
    public function reset(object $client): void
    {
        // Redis does not need to be reset like database transactions
        // You can re-select the database if needed
        if ($client instanceof Connection && isset($this->config['database']) && $this->config['database'] !== 0) {
            $client->select($this->config['database']);
        }
    }

    /**
     * Get the time since the last query.
     */
    public function getLastQueryTime(object $client): int
    {
        if ($client instanceof Connection && method_exists($client, 'getLastQueryTime')) {
            return $client->getLastQueryTime();
        }
        return 0;
    }
}
