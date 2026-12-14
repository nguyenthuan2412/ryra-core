<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use ReflectionClass;
use RuntimeException;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Container\Container;
use Ryra\Core\MongoDB\Connection;
use Ryra\Core\MongoDB\DB;
use Ryra\Core\MongoDB\MongoDBServiceProvider;
use Ryra\Core\MongoDB\Query\Builder;
use Ryra\Core\MongoDB\Support\Bson;
use stdClass;

class ConnectionTest extends MongoTestCase
{
    private ?App $app = null;

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->resetContainerState($this->app);
            $this->app = null;
        }

        parent::tearDown();
    }

    public function test_configure_connection_lifecycle_and_unknown_connection(): void
    {
        $this->assertSame('mongodb', DB::getDefault());

        $first = DB::connection();
        $this->assertInstanceOf(Connection::class, $first);
        $this->assertSame('mongodb', $first->getName());
        $this->assertSame($first, DB::connection());
        $this->assertSame($first, DB::connection('mongodb'));
        $this->assertInstanceOf(\AsyncMongo\Client::class, DB::client());

        $builder = DB::collection('users');
        $this->assertInstanceOf(Builder::class, $builder);
        $this->assertSame('users', $builder->getCollectionName());
        $this->assertSame($first, $builder->getConnection());

        DB::purge('mongodb');
        $second = DB::connection();
        $this->assertNotSame($first, $second);

        DB::addConnection('secondary', [
            'driver' => 'mongodb',
            'uri' => $this->uri,
            'database' => 'other_db',
        ], true);

        $this->assertSame('secondary', DB::getDefault());
        $secondary = DB::connection();
        $this->assertSame('secondary', $secondary->getName());
        $this->assertSame('other_db', $secondary->getDatabaseName());

        DB::setDefault('mongodb');
        $this->assertSame('mongodb', DB::getDefault());
        DB::purge('secondary');
    }

    public function test_unknown_connection_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MongoDB connection [missing] is not configured.');

        DB::connection('missing');
    }

    public function test_connection_config_options_and_client_creation(): void
    {
        $connection = new Connection([
            'uri' => 'mongodb://example.com:27017',
            'database' => 'app_db',
            'uri_options' => ['appname' => 'tests'],
            'driver_options' => ['maxPoolSize' => 5],
        ]);

        $this->assertSame('mongodb://example.com:27017', $connection->getUri());
        $this->assertSame('app_db', $connection->getDatabaseName());
        $this->assertSame(['appname' => 'tests'], $connection->uriOptions());

        $options = $connection->driverOptions();
        $this->assertSame(5, $options['maxPoolSize']);
        $this->assertSame(['root' => 'array', 'document' => 'array', 'array' => 'array'], $options['typeMap']);
        $this->assertInstanceOf(\AsyncMongo\Client::class, $connection->client());

        $customTypeMap = new Connection([
            'driver_options' => ['typeMap' => ['root' => 'array']],
        ]);
        $this->assertSame(['root' => 'array'], $customTypeMap->driverOptions()['typeMap']);

        $injected = new \AsyncMongo\Client('mongodb://127.0.0.1:27017');
        $withClient = new Connection(['client' => $injected]);
        $this->assertSame($injected, $withClient->client());

        $withFactory = new Connection(['client' => static fn (): \AsyncMongo\Client => new \AsyncMongo\Client()]);
        $this->assertInstanceOf(\AsyncMongo\Client::class, $withFactory->client());

        $invalidFactory = new Connection(['client' => static fn (): stdClass => new stdClass()]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The MongoDB client factory must return an AsyncMongo\\Client instance.');
        $invalidFactory->client();
    }

    public function test_connection_selects_database_and_collection_lazily(): void
    {
        $connection = DB::connection();

        $database = $connection->database();
        $this->assertSame($this->database, $database->getDatabaseName());

        $collection = $connection->collection('users');
        $this->assertSame('users', $collection->getCollectionName());
        $this->assertSame($this->database, $collection->getDatabaseName());

        $other = $connection->selectCollection('users', 'other_db');
        $this->assertSame('other_db', $other->getDatabaseName());

        $databaseAgain = $connection->selectDatabase('other_db');
        $this->assertSame('other_db', $databaseAgain->getDatabaseName());
    }

    public function test_database_service_provider_boots_from_config(): void
    {
        $this->app = App::getInstance();
        $this->resetContainerState($this->app);

        $config = new Repository();
        $config->set('database', [
            'default' => 'sqlite',
            'connections' => [
                'sqlite' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
                'mongodb' => [
                    'driver' => 'mongodb',
                    'uri' => $this->uri,
                    'database' => 'mongo_app',
                ],
            ],
        ]);

        $this->app->singleton('config', static fn () => $config);
        DB::purge();

        $provider = new MongoDBServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->assertSame('mongodb', DB::getDefault());
        $this->assertInstanceOf(Connection::class, DB::connection());
        $this->assertSame('mongo_app', DB::connection()->getDatabaseName());

        $this->expectException(RuntimeException::class);
        DB::connection('sqlite');
    }

    public function test_connection_crud_shortcuts_and_ping(): void
    {
        $this->requireMongo();

        $connection = DB::connection();
        $this->assertTrue($connection->ping());

        $insert = $connection->insertOne('direct', ['name' => 'direct', 'value' => 'x']);
        $this->assertNotNull($insert->getInsertedId());
        $this->assertSame(1, $connection->countDocuments('direct'));

        $found = $connection->findOne('direct', ['name' => 'direct']);
        $this->assertSame('x', Bson::toArray($found)['value']);

        $update = $connection->updateOne('direct', ['name' => 'direct'], ['$set' => ['value' => 'y']]);
        $this->assertSame(1, $update->getModifiedCount());
        $this->assertSame('y', Bson::toArray($connection->findOne('direct', ['name' => 'direct']))['value']);

        $connection->insertMany('direct', [['name' => 'a'], ['name' => 'b']]);
        $this->assertSame(3, $connection->countDocuments('direct'));

        $rows = [];

        foreach ($connection->find('direct', []) as $document) {
            $rows[] = Bson::toArray($document);
        }

        $this->assertCount(3, $rows);
        $this->assertSame(['direct'], $connection->distinct('direct', 'name', ['name' => 'direct']));

        $aggregate = $connection->aggregate('direct', [['$match' => ['name' => 'direct']]]);
        $aggregated = [];

        foreach ($aggregate as $document) {
            $aggregated[] = Bson::toArray($document);
        }

        $this->assertCount(1, $aggregated);

        $connection->createIndexes('direct', [['key' => ['name' => 1]]]);
        $names = iterator_to_array($connection->collection('direct')->listIndexNames());
        $this->assertContains('name_1', $names);

        $deleted = $connection->deleteMany('direct', []);
        $this->assertSame(3, $deleted->getDeletedCount());
        $this->assertSame(0, $connection->countDocuments('direct'));

        DB::insertOne('direct2', ['name' => 'via_db']);
        $this->assertSame(1, DB::countDocuments('direct2'));
        DB::deleteMany('direct2', []);

        $client = $connection->client();
        $connection->disconnect();
        $this->assertNotSame($client, $connection->client());
    }

    public function test_db_configure_from_config_only_uses_mongodb_connections(): void
    {
        $this->app = App::getInstance();
        $this->resetContainerState($this->app);

        $config = new Repository();
        $config->set('database', [
            'default' => 'mysql',
            'connections' => [
                'mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1'],
                'analytics' => [
                    'driver' => 'mongodb',
                    'uri' => $this->uri,
                    'database' => 'analytics_db',
                ],
            ],
        ]);

        $this->app->singleton('config', static fn () => $config);
        DB::purge();
        DB::configureFromConfig();

        $this->assertSame('analytics', DB::getDefault());
        $this->assertSame('analytics_db', DB::connection()->getDatabaseName());
    }

    private function resetContainerState(object $app): void
    {
        $reflection = new ReflectionClass(Container::class);

        foreach (['bindings', 'singletionInstances', 'scopedInstances', 'aliases'] as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $property->setAccessible(true);
            $property->setValue($app, []);
        }
    }
}
