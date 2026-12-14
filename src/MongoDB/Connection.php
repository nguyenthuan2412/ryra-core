<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB;

use AsyncMongo\Client;
use AsyncMongo\BSON\UTCDateTime;
use Ryra\Core\MongoDB\Exceptions\QueryException;
use RuntimeException;
use Throwable;

/**
 * MongoDB connection wrapper around the async-mongo Client.
 *
 * The AsyncMongo Client is coroutine/fiber safe and maintains its own
 * connection pool, so one Connection per named database is normally enough for
 * a worker process. A custom Client instance (or factory) may be injected via
 * the "client" config key, primarily useful for testing or custom setups.
 */
class Connection
{
    protected ?Client $connection = null;

    protected ?string $name = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(protected array $config = [])
    {
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    public function getDatabaseName(): string
    {
        return (string) ($this->config['database'] ?? '');
    }

    public function getUri(): string
    {
        return (string) ($this->config['uri'] ?? $this->config['dsn'] ?? 'mongodb://127.0.0.1:27017');
    }

    /**
     * Get the underlying AsyncMongo client (lazily created).
     */
    public function client(): Client
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $configured = $this->config['client'] ?? null;

        if ($configured instanceof Client) {
            return $this->connection = $configured;
        }

        if (is_callable($configured)) {
            $client = $configured($this->config);

            if (!$client instanceof Client) {
                throw new RuntimeException('The MongoDB client factory must return an AsyncMongo\\Client instance.');
            }

            return $this->connection = $client;
        }

        if (is_string($configured) && class_exists($configured)) {
            $client = new $configured($this->getUri(), $this->uriOptions(), $this->driverOptions());

            if (!$client instanceof Client) {
                throw new RuntimeException('The MongoDB client class must extend AsyncMongo\\Client.');
            }

            return $this->connection = $client;
        }

        return $this->connection = $this->createConnection($this->getUri(), [
            'uri_options' => $this->uriOptions(),
            'driver_options' => $this->driverOptions(),
        ]);
    }

    /**
     * Create the AsyncMongo client for the configured URI/options.
     *
     * @param array<string, mixed> $options
     */
    protected function createConnection(string $dns, array $options): Client
    {
        $uriOptions = $options['uri_options'] ?? ($options['uri'] ?? []);
        $driverOptions = $options['driver_options'] ?? ($options['driver'] ?? []);

        return new Client($dns, $uriOptions, $driverOptions);
    }

    /**
     * @return array<string, mixed>
     */
    public function uriOptions(): array
    {
        $options = $this->config['uri_options'] ?? [];

        return is_array($options) ? $options : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function driverOptions(): array
    {
        // "options" is supported as a backwards-friendly alias.
        $options = $this->config['driver_options'] ?? ($this->config['options'] ?? []);

        if (!is_array($options)) {
            $options = [];
        }

        // Plain arrays are faster and easier to hydrate; BSON scalar types
        // (ObjectId, UTCDateTime, ...) stay as objects.
        if (!isset($options['typeMap'])) {
            $options['typeMap'] = ['root' => 'array', 'document' => 'array', 'array' => 'array'];
        }

        return $options;
    }

    /**
     * Select a database from the connection (uses the configured database by default).
     */
    public function database(?string $name = null): object
    {
        return $this->client()->selectDatabase($name ?? $this->getDatabaseName());
    }

    /**
     * Select a collection from the connection.
     */
    public function collection(string $collection, ?string $database = null): object
    {
        return $this->client()->selectCollection($database ?? $this->getDatabaseName(), $collection);
    }

    public function selectCollection(string $collection, ?string $database = null): object
    {
        return $this->collection($collection, $database);
    }

    public function selectDatabase(?string $name = null): object
    {
        return $this->database($name);
    }

    public function raw(): Client
    {
        return $this->client();
    }

    public function ping(): bool
    {
        try {
            $this->database()->command(['ping' => 1]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function disconnect(): void
    {
        if ($this->connection !== null) {
            try {
                if (method_exists($this->connection, 'close')) {
                    $this->connection->close();
                } elseif (method_exists($this->connection, 'disconnect')) {
                    $this->connection->disconnect();
                }
            } catch (Throwable) {
                // Best-effort cleanup.
            }
        }

        $this->connection = null;
    }

    public function close(): void
    {
        $this->disconnect();
    }

    // ==================== Collection shortcut methods ====================

    public function find(string $collection, array|object $filter = [], array $options = []): mixed
    {
        return $this->collection($collection)->find($filter, $options);
    }

    public function findOne(string $collection, array|object $filter = [], array $options = []): mixed
    {
        return $this->collection($collection)->findOne($filter, $options);
    }

    public function insertOne(string $collection, array|object $document, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->insertOne($document, $options));
    }

    public function insertMany(string $collection, array $documents, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->insertMany($documents, $options));
    }

    public function updateOne(string $collection, array|object $filter, array|object $update, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->updateOne($filter, $update, $options));
    }

    public function updateMany(string $collection, array|object $filter, array|object $update, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->updateMany($filter, $update, $options));
    }

    public function replaceOne(string $collection, array|object $filter, array|object $replacement, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->replaceOne($filter, $replacement, $options));
    }

    public function deleteOne(string $collection, array|object $filter, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->deleteOne($filter, $options));
    }

    public function deleteMany(string $collection, array|object $filter, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->deleteMany($filter, $options));
    }

    public function countDocuments(string $collection, array|object $filter = [], array $options = []): int
    {
        return (int) $this->run(fn () => $this->collection($collection)->countDocuments($filter, $options));
    }

    public function estimatedDocumentCount(string $collection, array $options = []): int
    {
        return (int) $this->run(fn () => $this->collection($collection)->estimatedDocumentCount($options));
    }

    public function distinct(string $collection, string $field, array|object $filter = [], array $options = []): array
    {
        return (array) $this->run(fn () => $this->collection($collection)->distinct($field, $filter, $options));
    }

    public function aggregate(string $collection, array $pipeline, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->aggregate($pipeline, $options));
    }

    public function findOneAndUpdate(string $collection, array|object $filter, array|object $update, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->findOneAndUpdate($filter, $update, $options));
    }

    public function findOneAndDelete(string $collection, array|object $filter, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->findOneAndDelete($filter, $options));
    }

    public function findOneAndReplace(string $collection, array|object $filter, array|object $replacement, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->findOneAndReplace($filter, $replacement, $options));
    }

    public function bulkWrite(string $collection, array $operations, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->bulkWrite($operations, $options));
    }

    public function createIndex(string $collection, array|object $key, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->createIndex($key, $options));
    }

    public function createIndexes(string $collection, array $indexes, array $options = []): mixed
    {
        return $this->run(fn () => $this->collection($collection)->createIndexes($indexes, $options));
    }

    /**
     * Execute a callback against the connection and wrap driver errors.
     */
    protected function run(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (QueryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new QueryException($exception->getMessage(), (int) $exception->getCode(), $exception);
        }
    }
}
