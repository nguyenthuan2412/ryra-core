<?php

namespace Ryra\Core\Support\Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Container\Exception\ServiceNotFoundException;
use Ryra\Core\Support\Facade;
use Ryra\Core\Support\Manager;
use Ryra\Core\Support\Stringable;

class SupportTestManager extends Manager
{
    public function __construct(private string $default = 'in_memory')
    {
    }

    public function getDefaultDriver(): string
    {
        return $this->default;
    }

    public function createInMemoryDriver(string $value = 'memory'): Stringable
    {
        return new Stringable($value);
    }

    public function createFileDriver(): Stringable
    {
        return new Stringable('file');
    }
}

class SupportTestServiceFacade extends Facade
{
    protected static function getFacadeAccessor(): string|object
    {
        return 'support-test-service';
    }
}

class SupportTestObjectFacade extends Facade
{
    protected static function getFacadeAccessor(): string|object
    {
        return new Stringable('a');
    }
}

class ManagerTest extends TestCase
{
    private mixed $previousApp;

    protected function setUp(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
    }

    public function test_drivers(): void
    {
        $manager = new SupportTestManager();

        foreach ([1, 2] as $ignored) {
            $this->assertSame('memory', (string) $manager->driver());
            $this->assertSame('memory', (string) $manager->driver('in_memory'));
            $this->assertSame('memory', (string) $manager->driver('in-memory'));
            $this->assertSame('memory', (string) $manager->driver('InMemory'));
            $this->assertSame('file', (string) $manager->driver('file'));
        }

        $this->assertSame('x', (string) $manager->driver('in_memory', ['x']));
        $this->assertSame('memory!', (string) $manager->append('!'), 'other calls go to the default driver');
    }

    public function test_an_unknown_driver(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Driver [nope] is not supported by '.SupportTestManager::class.': there is no createNopeDriver() method.');
        (new SupportTestManager())->driver('nope');
    }

    /** Used to recurse until PHP crashed, hence the separate process. */
    #[RunInSeparateProcess]
    public function test_an_unknown_default_driver_is_an_error_not_a_crash(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Driver [nope] is not supported');
        (new SupportTestManager('nope'))->append('!');
    }

    public function test_facade_of_a_service(): void
    {
        App::getInstance()->singleton('support-test-service', static fn (): Stringable => new Stringable('service'));

        $this->assertSame('service!', (string) SupportTestServiceFacade::append('!'));
    }

    public function test_facade_of_an_object(): void
    {
        $this->assertSame('ab', (string) SupportTestObjectFacade::append('b'));
    }

    public function test_facade_of_a_missing_service(): void
    {
        $this->expectException(ServiceNotFoundException::class);
        $this->expectExceptionMessage('support-test-service service does not exist');
        SupportTestServiceFacade::append('!');
    }
}
