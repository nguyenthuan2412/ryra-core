<?php

declare(strict_types=1);

namespace Ryra\Core\Schedule\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Schedule\Attributes\Schedule;
use Ryra\Core\Schedule\CronExpression;
use Ryra\Core\Schedule\ScheduleEntry;
use Ryra\Core\Schedule\ScheduleManager;

final class ScheduleRegistrationTest extends TestCase
{
    public function test_an_unknown_class_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Schedule class "App\Missing" does not exist.');
        (new ScheduleManager())->register('App\Missing');
    }

    public function test_tasks_with_the_same_name_are_all_kept(): void
    {
        $manager = (new ScheduleManager())->register(SameNameFixture::class);

        $this->assertSame(
            ['sync', 'sync [0 1 * * *]', 'sync [0 1 * * *] #2', 'sync [0 1 * * *] #3'],
            \array_keys($manager->all()),
        );
        foreach ($manager->all() as $key => $entry) {
            $this->assertSame($key, $entry->key);
            $this->assertSame('sync', $entry->name());
        }
    }

    public function test_add_has_get(): void
    {
        $entry = new ScheduleEntry('manual', SameNameFixture::class, 'a', new Schedule('5 4 * * *'), new CronExpression('5 4 * * *'));
        $manager = new ScheduleManager();

        $this->assertFalse($manager->has('manual'));
        $this->assertNull($manager->get('manual'));
        $this->assertSame($manager, $manager->add($entry));
        $this->assertTrue($manager->has('manual'));
        $this->assertSame($entry, $manager->get('manual'));
        $this->assertSame(['manual'], \array_keys($manager->due(new DateTimeImmutable('2026-01-01 04:05'))));
        $this->assertSame([], $manager->due(new DateTimeImmutable('2026-01-01 04:06')));
    }

    public function test_the_expression_is_kept_as_written(): void
    {
        $this->assertSame(' @Daily ', (new CronExpression(' @Daily '))->getExpression());
    }

    /** Every minute of 2026 that matches, as "count first last". */
    private function year(string $expression): string
    {
        $cron = new CronExpression($expression);
        $date = new DateTimeImmutable('2026-01-01 00:00', new \DateTimeZone('UTC'));
        $matches = [];
        for ($time = $date->getTimestamp(), $end = $time + 365 * 86400; $time < $end; $time += 60) {
            // Only the minutes 0 and 1 are read for speed: every expression below is on one of them.
            if ($time % 3600 < 120 && $cron->matches($date->setTimestamp($time))) {
                $matches[] = \gmdate('m-d H:i', $time);
            }
        }

        return \count($matches) . ' ' . ($matches[0] ?? '') . ' ' . (\end($matches) ?: '');
    }

    public function test_aliases_over_a_year(): void
    {
        foreach ([
            '@yearly' => '1 01-01 00:00 01-01 00:00',
            '@annually' => '1 01-01 00:00 01-01 00:00',
            '@monthly' => '12 01-01 00:00 12-01 00:00',
            '@weekly' => '52 01-04 00:00 12-27 00:00', // Sundays
            '@daily' => '365 01-01 00:00 12-31 00:00',
            '@midnight' => '365 01-01 00:00 12-31 00:00',
            '@hourly' => '8760 01-01 00:00 12-31 23:00',
            '@every_minute' => '17520 01-01 00:00 12-31 23:01',
        ] as $alias => $expected) {
            $this->assertSame($expected, $this->year($alias), $alias);
        }
    }

    public function test_every_month_and_day_name(): void
    {
        for ($month = 1; $month <= 12; $month++) {
            $date = new DateTimeImmutable("2026-$month-15 00:00");
            foreach ([$date->format('M'), (string) $month] as $name) {
                $this->assertTrue((new CronExpression("0 0 15 $name *"))->matches($date), $name);
                $this->assertFalse((new CronExpression("0 0 15 $name *"))->matches($date->modify('+1 month')), $name);
            }
        }

        for ($day = 1; $day <= 7; $day++) {
            $date = new DateTimeImmutable("2026-02-$day 00:00");
            foreach ([$date->format('D'), $date->format('w')] as $name) {
                $this->assertTrue((new CronExpression("0 0 * * $name"))->matches($date), $name);
                $this->assertFalse((new CronExpression("0 0 * * $name"))->matches($date->modify('+1 day')), $name);
            }
        }
    }

    public function test_limits_of_each_field(): void
    {
        foreach (['0-59 0-23 1-31 1-12 0-7', '*/1 */1 */1 */1 */1', '59 23 31 12 7', '5-5 * * * *'] as $valid) {
            $this->assertTrue(CronExpression::isValid($valid), $valid);
        }
        foreach (['60 * * * *', '* 24 * * *', '* * 0 * *', '* * 32 * *', '* * * 0 *', '* * * 13 *', '* * * * 8', '*/0 * * * *'] as $invalid) {
            $this->assertFalse(CronExpression::isValid($invalid), $invalid);
        }
    }

    public function test_the_two_day_fields(): void
    {
        $friday13 = new DateTimeImmutable('2026-02-13 00:00');
        $sunday1 = new DateTimeImmutable('2026-02-01 00:00');

        foreach (['0 0 13 * ?', '0 0 13 * *', '0 0 ? * fri', '0 0 * * fri'] as $expression) {
            $this->assertTrue((new CronExpression($expression))->matches($friday13), $expression);
            $this->assertFalse((new CronExpression($expression))->matches($sunday1), $expression);
        }
        $this->assertTrue((new CronExpression('0 0 1 * fri'))->matches($friday13), 'either day');
        $this->assertTrue((new CronExpression('0 0 1 * fri'))->matches($sunday1), 'either day');
    }

    #[DataProvider('invalidExpressions')]
    public function test_invalid_expressions_explain_the_problem(string $expression, string $problem): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid cron expression \"$expression\": $problem");
        new CronExpression($expression);
    }

    public static function invalidExpressions(): array
    {
        return [
            ["* \0 * * *", 'empty field.'],
            ['1,,2 * * * *', 'empty list item.'],
            ['1, * * * *', 'empty list item.'],
            ['x * * * *', 'invalid value "x".'],
            ['1--5 * * * *', 'invalid value "-5".'],
            ['1/2/3 * * * *', 'invalid step "2/3".'],
            ['*/ * * * *', 'invalid step "".'],
            ['0 22-2 * * *', 'range "22-2" is reversed.'],
            ['0 24 * * *', 'value 24 is outside 0-23.'],
            ['0 0 0 * *', 'value 0 is outside 1-31.'],
            ['0 0 * foo *', 'unknown name "foo".'],
            ['@reboot', 'expected 5 fields'],
        ];
    }

    public function test_a_digit_next_to_a_name_is_refused(): void
    {
        $this->assertFalse(CronExpression::isValid('0 0 1 jan1 *'), 'read as "11": November');
    }

    public function test_a_class_with_an_invalid_schedule_registers_nothing(): void
    {
        $manager = new ScheduleManager();
        foreach ([1, 2] as $attempt) {
            try {
                $manager->register(InvalidFixture::class);
                $this->fail("Attempt $attempt must throw.");
            } catch (\InvalidArgumentException) {
                $this->assertSame([], \array_keys($manager->all()), "attempt $attempt");
            }
        }
    }
}

class SameNameFixture
{
    #[Schedule('0 0 * * *', name: 'sync')]
    #[Schedule('0 1 * * *', name: 'sync')]
    public function a(): void
    {
    }

    #[Schedule('0 1 * * *', name: 'sync')]
    #[Schedule('0 1 * * *', name: 'sync')]
    public function b(): void
    {
    }
}

class InvalidFixture
{
    #[Schedule('* * * * *', name: 'valid')]
    public function valid(): void
    {
    }

    #[Schedule('not a cron', name: 'invalid')]
    public function invalid(): void
    {
    }
}
