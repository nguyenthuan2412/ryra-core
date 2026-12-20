<?php

declare(strict_types=1);

namespace Ryra\Core\Schedule\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Schedule\Command\ScheduleListCommand;
use Ryra\Core\Schedule\Command\ScheduleRunCommand;
use Ryra\Core\Schedule\Command\ScheduleWorkCommand;
use Ryra\Core\Schedule\ScheduleManager;
use Ryra\Core\Schedule\ScheduleServiceProvider;
use Ryra\Core\Schedule\ScheduleWorker;

require_once __DIR__ . '/ScheduleFixtures.php';

final class ScheduleServiceProviderTest extends TestCase
{
    private ?object $previousApp;

    protected function setUp(): void
    {
        $instance = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);
        CommandFixture::$calls = [];
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
    }

    public function test_services(): void
    {
        $app = App::getInstance();
        (new ScheduleServiceProvider($app))->register();

        $this->assertInstanceOf(ScheduleManager::class, $app->get('schedule'));
        $this->assertSame($app->get('schedule'), $app->get(ScheduleManager::class));
        $this->assertInstanceOf(ScheduleWorker::class, $app->get('schedule.worker'));
        $this->assertSame($app->get('schedule.worker'), $app->get(ScheduleWorker::class));

        $app->get('schedule')->register(CommandFixture::class);
        $app->get('schedule.worker')->runOnce();
        $this->assertSame(['mail', 'report'], CommandFixture::$calls, 'the worker uses the same manager');
    }

    public function test_boot_registers_the_commands_and_the_schedules_of_the_modules(): void
    {
        $app = App::getInstance();
        $console = new class {
            public array $commands = [];

            public function register(string $command): void
            {
                $this->commands[] = $command;
            }
        };
        $modules = new class {
            public array $extends = [];

            public function addExtend(string $name, callable $callback): void
            {
                $this->extends[$name] = $callback;
            }
        };
        $app->singleton('console', static fn () => $console);
        $app->singleton('module.manager', static fn () => $modules);

        $provider = new ScheduleServiceProvider($app);
        $provider->register();
        $provider->boot();

        $this->assertSame(
            [ScheduleListCommand::class, ScheduleRunCommand::class, ScheduleWorkCommand::class],
            $console->commands,
        );

        $modules->extends['schedules']([CommandFixture::class, FailingFixture::class]);
        $modules->extends['schedules'](SlowFixture::class);
        $this->assertSame(
            ['mail:send', 'report', 'never', 'broken', 'slow'],
            \array_keys($app->get('schedule')->all()),
        );
    }

    public function test_the_task_class_comes_from_the_container(): void
    {
        $app = App::getInstance();
        $manager = (new ScheduleManager($app))->register(CommandFixture::class);
        $this->assertTrue($manager->execute($manager->get('report'))->succeeded());
        $this->assertSame(['report'], CommandFixture::$calls);

        $app->singleton(CommandFixture::class, static fn () => new class extends CommandFixture {
            public function report(): void
            {
                self::$calls[] = 'from the container';
            }
        });
        $manager->execute($manager->get('report'));
        $this->assertSame(['report', 'from the container'], CommandFixture::$calls);

        // Without an App, the current one is used.
        $this->assertTrue((new ScheduleManager())->execute($manager->get('report'))->succeeded());
    }
}
