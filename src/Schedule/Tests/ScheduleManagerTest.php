<?php

namespace Ryra\Core\Schedule\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Schedule\Attributes\Schedule as ScheduleAttribute;
use Ryra\Core\Schedule\ScheduleManager;

class ManagerTestSchedule
{
    /** @var string[] */
    public static array $calls = [];

    #[ScheduleAttribute('* * * * *', name: 'every-minute')]
    public function everyMinute(): string
    {
        self::$calls[] = 'every-minute';

        return 'every-minute-result';
    }

    #[ScheduleAttribute('0 0 * * *')]
    private function midnight(): void
    {
        self::$calls[] = 'midnight';
    }

    #[ScheduleAttribute('0 9 * * *', timezone: 'Asia/Ho_Chi_Minh')]
    public function morning(): void
    {
        self::$calls[] = 'morning';
    }

    #[ScheduleAttribute('* * * * *', name: 'failing')]
    public function failing(): never
    {
        self::$calls[] = 'failing';

        throw new \RuntimeException('boom');
    }

    public function notASchedule(): void
    {
        self::$calls[] = 'not-a-schedule';
    }
}

class ManagerTestScheduleWithInvalidTimezone
{
    #[ScheduleAttribute('* * * * *', timezone: 'Mars/Olympus')]
    public function run(): void {}
}

class ScheduleManagerTest extends TestCase
{
    protected function setUp(): void
    {
        ManagerTestSchedule::$calls = [];
    }

    private function manager(): ScheduleManager
    {
        return new ScheduleManager(resolver: fn (string $class) => new $class());
    }

    private function at(string $datetime, string $timezone = 'UTC'): DateTimeImmutable
    {
        return new DateTimeImmutable($datetime, new DateTimeZone($timezone));
    }

    public function test_register_discovers_attributed_methods(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);
        $all = $manager->all();

        $this->assertCount(4, $all);
        $this->assertArrayHasKey('every-minute', $all);
        $this->assertArrayHasKey('failing', $all);
        $this->assertArrayHasKey(ManagerTestSchedule::class . '::midnight', $all);
        $this->assertArrayHasKey(ManagerTestSchedule::class . '::morning', $all);

        $this->assertSame('* * * * *', $all['every-minute']->cron());
        $this->assertSame(ManagerTestSchedule::class, $all['every-minute']->class);
        $this->assertSame('everyMinute', $all['every-minute']->method);
    }

    public function test_registering_same_class_twice_does_not_duplicate(): void
    {
        $manager = $this->manager();
        $manager->register(ManagerTestSchedule::class);
        $manager->register(ManagerTestSchedule::class);

        $this->assertCount(4, $manager->all());
    }

    public function test_due_matches_current_minute(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);

        // 12:30 UTC -> only every-minute and failing are due.
        $due = $manager->due($this->at('2025-05-13 12:30:00'));
        $this->assertSame(['every-minute', 'failing'], \array_keys($due));

        // 00:00 UTC -> midnight is also due.
        $due = $manager->due($this->at('2025-05-13 00:00:00'));
        $this->assertArrayHasKey(ManagerTestSchedule::class . '::midnight', $due);
    }

    public function test_schedule_timezone_is_used(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);
        $morningKey = ManagerTestSchedule::class . '::morning';

        // 09:00 Asia/Ho_Chi_Minh == 02:00 UTC.
        $this->assertArrayHasKey($morningKey, $manager->due($this->at('2025-05-13 02:00:00')));
        $this->assertArrayNotHasKey($morningKey, $manager->due($this->at('2025-05-13 09:00:00')));
    }

    public function test_execute_invokes_public_method_and_returns_value(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);
        $entry = $manager->get('every-minute');

        $result = $manager->execute($entry);

        $this->assertTrue($result->succeeded());
        $this->assertFalse($result->failed());
        $this->assertSame('every-minute-result', $result->value);
        $this->assertSame(['every-minute'], ManagerTestSchedule::$calls);
        $this->assertNotNull($result->startedAt);
        $this->assertGreaterThanOrEqual(0.0, $result->durationMs);
    }

    public function test_execute_can_invoke_private_method(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);
        $entry = $manager->get(ManagerTestSchedule::class . '::midnight');

        $result = $manager->execute($entry);

        $this->assertTrue($result->succeeded());
        $this->assertSame(['midnight'], ManagerTestSchedule::$calls);
    }

    public function test_execute_captures_exceptions_in_result(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);
        $entry = $manager->get('failing');

        $result = $manager->execute($entry);

        $this->assertTrue($result->failed());
        $this->assertFalse($result->succeeded());
        $this->assertInstanceOf(\RuntimeException::class, $result->exception);
        $this->assertSame('boom', $result->exception->getMessage());
        $this->assertSame(['failing'], ManagerTestSchedule::$calls);
    }

    public function test_invalid_timezone_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->manager()->register(ManagerTestScheduleWithInvalidTimezone::class);
    }

    public function test_clear_removes_all_schedules(): void
    {
        $manager = $this->manager()->register(ManagerTestSchedule::class);
        $manager->clear();

        $this->assertSame([], $manager->all());
        $this->assertFalse($manager->has('every-minute'));
    }
}
