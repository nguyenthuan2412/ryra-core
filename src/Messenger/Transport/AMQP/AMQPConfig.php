<?php

namespace Ryra\Core\Messenger\Transport\AMQP;

use PhpAmqpLib\Wire\AMQPTable;

/**
 * Read the AMQP connection configuration (config/messenger.php -> connections.amqp).
 *
 *  hosts : list of hosts [{host, port, user, password, vhost}] (try each connection)
 *  queue : default queue when message is not specified
 *  prefetch: number of messages the worker receives first (= number of messages processed in parallel)
 *  exchanges : declare exchange {name: {type, durable, auto_delete, arguments}}
 *  queues : declare queue {name: {durable, exclusive, auto_delete, arguments, exchange}};
 *              undeclared queue uses default: durable, no exclusive, no auto_delete.
 */
class AMQPConfig
{
    protected const QUEUE_DEFAULTS = ['durable' => true, 'exclusive' => false, 'auto_delete' => false, 'arguments' => [], 'exchange' => null];
    protected const EXCHANGE_DEFAULTS = ['type' => 'direct', 'durable' => true, 'auto_delete' => false, 'arguments' => []];

    public function __construct(private array $config)
    {
    }

    /** @return array<int, array{host: string, port: int, user: string, password: string, vhost: string}> */
    public function getHosts(): array
    {
        $hosts = $this->config['hosts'] ?? [];
        if ($hosts === []) {
            $hosts = [[]];
        }

        return array_map(fn (array $h) => [
            'host' => (string) ($h['host'] ?? '127.0.0.1'),
            'port' => (int) ($h['port'] ?? 5672),
            'user' => (string) ($h['user'] ?? 'guest'),
            'password' => (string) ($h['password'] ?? 'guest'),
            'vhost' => (string) ($h['vhost'] ?? '/'),
        ], array_values($hosts));
    }

    public function getHost(): array
    {
        return $this->getHosts()[0];
    }

    public function defaultQueue(): string
    {
        return (string) ($this->config['queue'] ?? '') ?: 'default';
    }

    public function prefetch(): int
    {
        return max(1, (int) ($this->config['prefetch'] ?? 1));
    }

    /** Socket read/write and heartbeat latency (seconds). */
    public function timeouts(): array
    {
        return [
            'connection' => (float) ($this->config['connection_timeout'] ?? 5.0),
            'read_write' => (float) ($this->config['read_write_timeout'] ?? 130.0),
            'heartbeat' => (int) ($this->config['heartbeat'] ?? 60),
        ];
    }

    /** @return array{durable: bool, exclusive: bool, auto_delete: bool, arguments: AMQPTable, exchange: ?string} */
    public function getQueueConfig(string $name): array
    {
        $cfg = array_merge(self::QUEUE_DEFAULTS, (array) ($this->config['queues'][$name] ?? []));
        $cfg['arguments'] = self::table($cfg['arguments']);

        return $cfg;
    }

    public function hasExchange(string $name): bool
    {
        return isset($this->config['exchanges'][$name]);
    }

    /** @return array{type: string, durable: bool, auto_delete: bool, arguments: AMQPTable} */
    public function getExchangeConfig(string $name): array
    {
        $cfg = array_merge(self::EXCHANGE_DEFAULTS, (array) ($this->config['exchanges'][$name] ?? []));
        $cfg['arguments'] = self::table($cfg['arguments']);

        return $cfg;
    }

    protected static function table(mixed $args): AMQPTable
    {
        return $args instanceof AMQPTable ? $args : new AMQPTable(is_array($args) ? $args : []);
    }
}
