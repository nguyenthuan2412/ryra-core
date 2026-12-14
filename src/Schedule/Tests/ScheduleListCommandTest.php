<?php

namespace Ryra\Core\Schedule\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Schedule\Attributes\Schedule as ScheduleAttribute;
use Ryra\Core\Schedule\Command\ScheduleListCommand;
use Ryra\Core\Schedule\ScheduleManager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ListCommandTestSchedule
{
    #[ScheduleAttribute('* * * * *', name: 'every-minute')]
    public function everyMinute(): void {}

    #[ScheduleAttribute('0 2 * * *', timezone: 'Asia/Ho_Chi_Minh', withoutOverlapping: true)]
    public function cleanup(): void {}
}

class ScheduleListCommandTest extends TestCase
{
    private function runCommand(ScheduleManager $manager): string
    {
        $command = new ScheduleListCommand();
        $property = new \ReflectionProperty($command, 'manager');
        $property->setValue($command, $manager);

        $output = new BufferedOutput();
        $command->execute(new ArrayInput([]), $output);

        return $output->fetch();
    }

    public function test_command_name_is_schedule_list(): void
    {
        $command = new ScheduleListCommand();

        $this->assertSame('schedule:list', $command->getName());
    }

    public function test_lists_registered_schedules_in_a_table(): void
    {
        $manager = (new ScheduleManager(resolver: fn (string $class) => new $class()))
            ->register(ListCommandTestSchedule::class);

        $output = $this->runCommand($manager);

        $this->assertStringContainsString('Registered schedules (2)', $output);
        $this->assertStringContainsString('Name', $output);
        $this->assertStringContainsString('Cron', $output);
        $this->assertStringContainsString('Timezone', $output);
        $this->assertStringContainsString('Handler', $output);
        $this->assertStringContainsString('Without overlap', $output);
        $this->assertStringContainsString('every-minute', $output);
        $this->assertStringContainsString('* * * * *', $output);
        $this->assertStringContainsString('cleanup', $output);
        $this->assertStringContainsString('Asia/Ho_Chi_Minh', $output);
        $this->assertStringContainsString(ListCommandTestSchedule::class . '::cleanup', $output);
        $this->assertStringContainsString('yes', $output);
    }

    public function test_reports_when_no_schedules_are_registered(): void
    {
        $output = $this->runCommand(new ScheduleManager());

        $this->assertStringContainsString('Registered schedules (0)', $output);
        $this->assertStringContainsString('No schedules registered.', $output);
    }
}
