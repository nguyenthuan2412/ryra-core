<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;

abstract class DatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->resetDatabaseState();
    }

    protected function tearDown(): void
    {
        DB::purge();
        Model::flushMetadata();
        Model::unsetEventDispatcher();

        $this->resetDatabaseState(false);

        parent::tearDown();
    }

    protected function resetDatabaseState(bool $configure = true): void
    {
        $this->resetStaticProperties(DB::class, [
            'configs',
            'connections',
            'dbPools',
            'default',
        ]);

        Model::flushMetadata();
        Model::unsetEventDispatcher();

        if ($configure) {
            DB::configure([
                'default' => 'sqlite',
                'sqlite' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
            ]);

            $this->createSchema();
        }
    }

    protected function createSchema(): void
    {
    }

    /**
     * @param class-string $class
     * @param list<string> $properties
     */
    protected function resetStaticProperties(string $class, array $properties): void
    {
        $reflection = new ReflectionClass($class);

        foreach ($properties as $property) {
            if (!$reflection->hasProperty($property)) {
                continue;
            }

            $propertyReflection = $reflection->getProperty($property);
            $propertyReflection->setAccessible(true);

            $defaults = $propertyReflection->getDefaultValue();

            $propertyReflection->setValue(null, $defaults);
        }
    }
}
