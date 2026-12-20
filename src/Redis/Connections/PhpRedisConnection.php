<?php

namespace Ryra\Core\Redis\Connections;

use Closure;
use Redis;
use RedisException;
use Throwable;

class PhpRedisConnection extends Connection
{
    public function __construct(Redis $client)
    {
        parent::__construct($client);
    }

    /**
     * {@inheritdoc}
     */
    public function ping(): bool
    {
        try {
            $result = $this->client->ping();
            return $result === true || $result === '+PONG';
        } catch (RedisException $e) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function disconnect(): void
    {
        $this->client->close();
    }

    /**
     * {@inheritdoc}
     */
    public function type(string $key): string
    {
        return $this->execute('type', [$key], static fn($type) => match ($type) {
            Redis::REDIS_STRING => 'string',
            Redis::REDIS_SET => 'set',
            Redis::REDIS_LIST => 'list',
            Redis::REDIS_ZSET => 'zset',
            Redis::REDIS_HASH => 'hash',
            Redis::REDIS_STREAM => 'stream',
            default => 'none',
        }, 'none');
    }

    /**
     * {@inheritdoc}
     */
    public function lrem(string $key, int $count, mixed $value): int
    {
        return $this->int('lrem', $key, $value, $count);
    }

    /**
     * {@inheritdoc}
     */
    public function eval(string $script, array $keys = [], array $args = []): mixed
    {
        return $this->value('eval', $script, [...array_values($keys), ...array_values($args)], count($keys));
    }

    /**
     * {@inheritdoc}
     */
    public function evalsha(string $sha, array $keys = [], array $args = []): mixed
    {
        return $this->value('evalsha', $sha, [...array_values($keys), ...array_values($args)], count($keys));
    }

    protected function readMessages(string $method, array $channels, Closure $receive): void
    {
        $stop = null;

        try {
            $this->client->{$method}($channels, static function (Redis $redis, string ...$message) use ($receive, &$stop) {
                try {
                    // subscribe: channel, message. psubscribe: pattern, channel, message.
                    $receive(...(count($message) === 3 ? [$message[1], $message[2], $message[0]] : $message));
                } catch (Throwable $e) {
                    // phpredis would go on reading until the timeout. Closing the socket ends the loop.
                    $stop = $e;
                    $redis->close();
                }
            });
        } catch (RedisException $e) {
            throw $stop ?? $e;
        }
    }

    protected function scanPage(?int &$cursor, string $pattern, int $count): array
    {
        $this->lastQueryTime = time();
        $this->client->clearLastError();

        $keys = $this->client->scan($cursor, $pattern, $count);
        $this->throwLastError();

        return $keys ?: [];
    }

    protected function execTransaction(): array|false
    {
        // Not cleared before: the error of a command refused by MULTI makes EXEC return only false.
        $results = $this->client->exec();
        $this->throwLastError();

        return is_array($results) ? $results : false;
    }

    protected function execute(string $method, array $arguments, Closure $convert, mixed $queued): mixed
    {
        $this->lastQueryTime = time();

        if (!$this->inTransaction) {
            $this->client->clearLastError();
        }

        $result = $this->client->{$method}(...$arguments);

        if ($result instanceof Redis) {
            $this->queue[] = $convert;
            return $queued;
        }

        if ($result === false) {
            $this->throwLastError();
        }

        return $convert($result);
    }

    /**
     * phpredis returns false for a refused command and keeps the reason aside.
     */
    protected function throwLastError(): void
    {
        $error = $this->client->getLastError();

        if ($error !== null) {
            $this->client->clearLastError();
            throw new RedisException($error);
        }
    }

    protected function setArguments(mixed $options): array
    {
        $options = $this->parseSetOptions($options);

        return $options === [] ? [] : [$options];
    }

    protected function prefix(): string
    {
        return (string) $this->client->getOption(Redis::OPT_PREFIX);
    }
}
