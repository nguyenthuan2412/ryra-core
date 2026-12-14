<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Container\Container;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\DatabaseServiceProvider;
use Ryra\Core\Database\Model;
use Ryra\Core\Event\EventDispatcher;

class DatabaseServiceProviderTest extends TestCase
{
    private App $app;

    private Repository $config;

    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(\Swoole\Coroutine::class)) {
            $this->markTestSkipped('Swoole coroutine extension is required.');
        }

        DB::purge();
        Model::flushMetadata();
        Model::unsetEventDispatcher();

        $this->app = App::getInstance();
        $this->resetContainerState($this->app);

        $this->config = new Repository();
        $this->config->set('database', [
            'default' => 'sqlite',
            'connections' => [
                'sqlite' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
            ],
        ]);

        $this->dispatcher = new EventDispatcher();

        $this->app->singleton('config', fn () => $this->config);
        $this->app->singleton('events', fn () => $this->dispatcher);
    }

    protected function tearDown(): void
    {
        DB::purge();
        Model::flushMetadata();
        Model::unsetEventDispatcher();

        $this->resetContainerState($this->app);

        parent::tearDown();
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

    public function test_register_is_callable(): void
    {
        $provider = new DatabaseServiceProvider($this->app);
        $provider->register();

        $provider->boot();

        $this->assertSame('sqlite', DB::getDefault());
        $this->assertInstanceOf(Connection::class, DB::connection());
    }

    public function test_boot_configures_database_and_sets_event_dispatcher(): void
    {
        $provider = new DatabaseServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->assertSame('sqlite', DB::getDefault());
        $this->assertSame($this->dispatcher, Model::getEventDispatcher());
        $this->assertSame($this->dispatcher, EventFixtureModel::getEventDispatcher());
    }

    public function test_boot_skips_dispatcher_when_events_service_is_missing(): void
    {
        $this->resetContainerState($this->app);
        $this->app->singleton('config', fn () => $this->config);

        $provider = new DatabaseServiceProvider($this->app);
        $provider->boot();

        $this->assertNull(Model::getEventDispatcher());
        $this->assertSame('sqlite', DB::getDefault());
    }
}

class EventFixtureModel extends Model
{
}
