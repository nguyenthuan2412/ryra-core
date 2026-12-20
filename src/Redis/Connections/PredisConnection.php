<?php

namespace Ryra\Core\Redis\Connections;

use Closure;
use Predis\Client;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Predis\Response\Status;

class PredisConnection extends Connection
{
    public function __construct(Client $client)
    {
        parent::__construct($client);
    }

    /**
     * {@inheritdoc}
     */
    public function ping(): bool
    {
        try {
            return (string) $this->client->ping() === 'PONG';
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function disconnect(): void
    {
        $this->client->disconnect();
    }

    /**
     * Predis reports a socket closed by the server only on the next command. Close it now:
     * Predis then connects again by itself.
     */
    public function refresh(): void
    {
        $connection = $this->client->getConnection();

        if (!$connection->isConnected()) {
            return;
        }

        $stream = $connection->getResource();

        if (is_resource($stream) ? feof($stream) : $stream->eof()) {
            $connection->disconnect();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function type(string $key): string
    {
        return $this->execute('type', [$key], static fn($type) => (string) $type, 'none');
    }

    /**
     * {@inheritdoc}
     */
    public function eval(string $script, array $keys = [], array $args = []): mixed
    {
        return $this->value('eval', $script, count($keys), ...array_values($keys), ...array_values($args));
    }

    /**
     * {@inheritdoc}
     */
    public function evalsha(string $sha, array $keys = [], array $args = []): mixed
    {
        return $this->value('evalsha', $sha, count($keys), ...array_values($keys), ...array_values($args));
    }

    protected function readMessages(string $method, array $channels, Closure $receive): void
    {
        $loop = $this->client->pubSubLoop();
        $loop->{$method}(...$channels);

        foreach ($loop as $message) {
            if ($message->kind === 'message') {
                $receive($message->channel, $message->payload);
            } elseif ($message->kind === 'pmessage') {
                $receive($message->channel, $message->payload, $message->pattern);
            }
        }
    }

    protected function scanPage(?int &$cursor, string $pattern, int $count): array
    {
        do {
            [$next, $keys] = $this->execute(
                'scan',
                [$cursor ?? 0, ['MATCH' => $this->prefix() . $pattern, 'COUNT' => $count]],
                static fn($page) => $page,
                null,
            );
            $cursor = (int) $next;
        } while ($keys === [] && $cursor !== 0);

        return $keys;
    }

    protected function execTransaction(): array|false
    {
        $results = $this->client->exec();

        if (!is_array($results)) {
            return false;
        }

        foreach ($results as $result) {
            if ($result instanceof ErrorInterface) {
                throw new ServerException($result->getMessage());
            }
        }

        return array_map($this->plain(...), $results);
    }

    protected function execute(string $method, array $arguments, Closure $convert, mixed $queued): mixed
    {
        $this->lastQueryTime = time();

        $command = $this->client->createCommand($method, $arguments);
        $result = $this->client->executeCommand($command);

        if ($result instanceof Status && $result->getPayload() === 'QUEUED') {
            // The values returned by EXEC are not parsed by Predis.
            $this->queue[] = static fn($value) => $convert(
                is_array($value) ? $command->parseResponse($value) : $value
            );
            return $queued;
        }

        return $convert($this->plain($result));
    }

    /**
     * A status is an object in Predis: "OK" becomes true, the others their text.
     */
    protected function plain(mixed $value): mixed
    {
        if (!$value instanceof Status) {
            return $value;
        }

        return $value->getPayload() === 'OK' ? true : $value->getPayload();
    }

    protected function prefix(): string
    {
        return (string) $this->client->getOptions()->prefix?->getPrefix();
    }
}
