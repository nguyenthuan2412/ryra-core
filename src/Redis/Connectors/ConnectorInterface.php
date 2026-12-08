<?php

namespace Ryra\Core\Redis\Connectors;

use Ryra\Core\Redis\Connections\Connection;

interface ConnectorInterface
{
    /**
     * Create a new Redis connection.
     */
    public function connect(array $config): Connection;
}
