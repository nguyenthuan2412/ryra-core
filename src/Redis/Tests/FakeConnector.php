<?php

namespace Ryra\Core\Redis\Tests;

use Ryra\Core\Redis\Connections\Connection;
use Ryra\Core\Redis\Connectors\ConnectorInterface;

class FakeConnector implements ConnectorInterface
{
    public static Connection $connection;

    public function connect(array $config): Connection
    {
        return self::$connection;
    }
}
