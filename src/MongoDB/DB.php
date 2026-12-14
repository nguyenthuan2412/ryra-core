<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB;

use Ryra\Core\App;
use Ryra\Core\MongoDB\Query\Builder;
use RuntimeException;

/**
 * Static connection manager for MongoDB models and raw query builders.
 *
 * Usage mirrors Ryra\Core\Database\DB:
 *
 *   DB::addConnection('mongodb', ['uri' => 'mongodb://127.0.0.1:27017', 'database' => 'app']);
 *   DB::collection('users')->where('age', '>=', 18)->get();
 *
 * @method static \AsyncMongo\Client client()
 * @method static object database(?string $name = null)
 * @method static object collection(string $collection, ?string $database = null)
 * @method static mixed find(string $collection, array|object $filter = [], array $options = [])
 * @method static mixed findOne(string $collection, array|object $filter = [], array $options = [])
 * @method static mixed insertOne(string $collection, array|object $document, array $options = [])
 * @method static mixed insertMany(string $collection, array $documents, array $options = [])
 * @method static mixed updateOne(string $collection, array|object $filter, array|object $update, array $options = [])
 * @method static mixed updateMany(string $collection, array|object $filter, array|object $update, array $options = [])
 * @method static mixed replaceOne(string $collection, array|object $filter, array|object $replacement, array $options = [])
 * @method static mixed deleteOne(string $collection, array|object $filter, array $options = [])
 * @method static mixed deleteMany(string $collection, array|object $filter, array $options = [])
 * @method static int countDocuments(string $collection, array|object $filter = [], array $options = [])
 * @method static int estimatedDocumentCount(string $collection, array $options = [])
 * @method static array distinct(string $collection, string $field, array|object $filter = [], array $options = [])
 * @method static mixed aggregate(string $collection, array $pipeline, array $options = [])
 * @method static mixed findOneAndUpdate(string $collection, array|object $filter, array|object $update, array $options = [])
 * @method static mixed findOneAndDelete(string $collection, array|object $filter, array $options = [])
 * @method static mixed findOneAndReplace(string $collection, array|object $filter, array|object $replacement, array $options = [])
 * @method static mixed bulkWrite(string $collection, array $operations, array $options = [])
 * @method static mixed createIndex(string $collection, array|object $key, array $options = [])
 * @method static mixed createIndexes(string $collection, array $indexes, array $options = [])
 * @method static bool ping()
 */
final class DB
{
    /** @var array<string, array<string, mixed>> */
    private static array $configs = [];

    /** @var array<string, Connection> */
    private static array $connections = [];

    private static ?string $default = null;

    /**
     * @param array<string, mixed> $config
     */
    public static function addConnection(string $name, array $config, bool $default = false): void
    {
        self::purge($name);
        self::$configs[$name] = $config;

        if ($default || self::$default === null) {
            self::$default = $name;
        }
    }

    /**
     * @param array<string, mixed> $configs name => config, may contain a "default" string key
     */
    public static function configure(array $configs, ?string $default = null): void
    {
        foreach ($configs as $name => $config) {
            if ($name === 'default' && is_string($config)) {
                $default ??= $config;
                continue;
            }

            if (is_array($config)) {
                self::addConnection($name, $config);
            }
        }

        if ($default !== null) {
            self::$default = $default;
        }
    }

    public static function setDefault(string $name): void
    {
        self::$default = $name;
    }

    public static function getDefault(): ?string
    {
        return self::$default;
    }

    public static function connection(?string $name = null): Connection
    {
        self::configureFromConfig();

        $name ??= self::$default;

        if ($name === null) {
            $name = array_key_first(self::$configs);
        }

        if ($name === null) {
            throw new RuntimeException('No MongoDB connection has been configured.');
        }

        if (!isset(self::$configs[$name])) {
            throw new RuntimeException('MongoDB connection ['.$name.'] is not configured.');
        }

        return self::$connections[$name] ??= (new Connection(self::$configs[$name]))->setName($name);
    }

    public static function client(?string $connection = null): \AsyncMongo\Client
    {
        return self::connection($connection)->client();
    }

    /**
     * Get a raw query builder for a collection.
     */
    public static function collection(string $name, ?string $connection = null): Builder
    {
        return new Builder(self::connection($connection), $name);
    }

    public static function purge(?string $name = null): void
    {
        if ($name === null) {
            foreach (self::$connections as $connection) {
                $connection->disconnect();
            }

            self::$connections = [];
            self::$configs = [];
            self::$default = null;

            return;
        }

        if (isset(self::$connections[$name])) {
            self::$connections[$name]->disconnect();
            unset(self::$connections[$name]);
        }
    }

    /**
     * Lazily read MongoDB connections from database.connections where the
     * driver is "mongodb".
     */
    public static function configureFromConfig(): void
    {
        if (self::$configs !== []) {
            return;
        }

        if (!App::hasService('config')) {
            return;
        }

        $repository = App::service('config');
        $config = is_object($repository) && method_exists($repository, 'get')
            ? $repository->get('database')
            : null;
        $connections = is_array($config) ? ($config['connections'] ?? []) : [];
        $mongo = [];

        foreach ($connections as $name => $connection) {
            if (is_array($connection) && ($connection['driver'] ?? null) === 'mongodb') {
                $mongo[$name] = $connection;
            }
        }

        if ($mongo === []) {
            $standalone = is_object($repository) && method_exists($repository, 'get')
                ? $repository->get('mongodb')
                : null;

            if (is_array($standalone) && (isset($standalone['uri']) || isset($standalone['dsn']))) {
                $mongo['mongodb'] = $standalone;
            }
        }

        if ($mongo === []) {
            return;
        }

        $default = null;
        $configuredDefault = is_array($config) ? ($config['default'] ?? null) : null;

        if (is_string($configuredDefault) && isset($mongo[$configuredDefault])) {
            $default = $configuredDefault;
        } elseif (isset($mongo['mongodb'])) {
            $default = 'mongodb';
        } else {
            $default = array_key_first($mongo);
        }

        self::configure($mongo, $default);
    }

    public static function __callStatic(string $method, array $parameters): mixed
    {
        return self::connection()->{$method}(...$parameters);
    }
}
