<?php

namespace Ryra\Core\HttpClient;

use Swoole\Coroutine\Http\Client;
use WeakMap;

/**
 * Kept-alive Swoole clients to one origin, for Http::pool().
 */
class ConnectionFactory implements \Ryra\Core\Contracts\Pool\ConnectionFactory
{
    /** @var WeakMap<Client, int> */
    private WeakMap $lastUsed;

    public function __construct(
        private string $host,
        private int $port,
        private bool $ssl,
    ) {
        $this->lastUsed = new WeakMap();
    }

    public function create(): object
    {
        $client                 = new Client($this->host, $this->port, $this->ssl);
        $this->lastUsed[$client] = time();

        return $client;
    }

    public function destroy(object $client): void
    {
        $client->close();
    }

    /**
     * Swoole reconnects by itself when the server has closed a kept-alive connection.
     */
    public function ping(object $client): bool
    {
        return true;
    }

    /**
     * Swoole keeps the body and the cookies the server set from one request to the next: the next
     * coroutine must not send them. Headers and method are set again by every request.
     */
    public function reset(object $client): void
    {
        $client->setData('');
        $client->setCookies([]);
        $this->lastUsed[$client] = time();
    }

    public function getLastQueryTime(object $client): int
    {
        return $this->lastUsed[$client] ?? 0;
    }
}
