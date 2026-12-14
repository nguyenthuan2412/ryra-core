<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Ryra\Core\MongoDB\DB;
use Ryra\Core\MongoDB\Model\Model;
use Ryra\Core\MongoDB\Support\Bson;

abstract class MongoTestCase extends TestCase
{
    protected string $database;

    protected string $uri;

    private bool $mongoReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(\AsyncMongo\Client::class)) {
            $this->markTestSkipped('The async-mongo extension (AsyncMongo\\Client) is required.');
        }

        $this->resetMongoState();
        $this->uri = getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017';
        $this->database = 'ryra_mongo_test_'.substr(md5(uniqid('', true)), 0, 10);

        DB::configure([
            'mongodb' => [
                'driver' => 'mongodb',
                'uri' => $this->uri,
                'database' => $this->database,
                'driver_options' => ['serverSelectionTimeoutMS' => 2000],
            ],
        ], 'mongodb');
    }

    protected function tearDown(): void
    {
        if ($this->mongoReady) {
            try {
                DB::connection()->client()->dropDatabase($this->database);
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
        }

        DB::purge();
        Model::flushMetadata();
        $this->resetMongoState(false);

        parent::tearDown();
    }

    /**
     * Skip integration tests when no MongoDB server is reachable.
     */
    protected function requireMongo(): void
    {
        if ($this->mongoReady) {
            return;
        }

        try {
            DB::connection()->ping();
            DB::connection()->client()->dropDatabase($this->database);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('MongoDB server is not available: '.$exception->getMessage());
        }

        $this->mongoReady = true;
    }

    private function resetMongoState(): void
    {
        $reflection = new ReflectionClass(DB::class);

        foreach (['configs', 'connections', 'default'] as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $property->setAccessible(true);
            $property->setValue(null, $property->getDefaultValue());
        }

        Model::flushMetadata();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function docs(string $collection): array
    {
        $result = [];
        $cursor = DB::connection()->collection($collection)->find();

        foreach ($cursor as $document) {
            $result[] = Bson::toArray($document);
        }

        return $result;
    }
}
