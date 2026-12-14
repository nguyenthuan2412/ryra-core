<?php

namespace Ryra\Core\Schedule\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Schedule\CronExpression;

class CronExpressionTest extends TestCase
{
    private function at(string $datetime, string $timezone = 'UTC'): DateTimeImmutable
    {
        return new DateTimeImmutable($datetime, new DateTimeZone($timezone));
    }

    public function test_every_minute_matches_any_time(): void
    {
        $cron = new CronExpression('* * * * *');

        $this->assertTrue($cron->matches($this->at('2025-05-13 12:34:56')));
        $this->assertTrue($cron->matches($this->at('2025-01-01 00:00:00')));
    }

    public function test_step_values(): void
    {
        $cron = new CronExpression('*/5 * * * *');

        $this->assertTrue($cron->matches($this->at('2025-05-13 12:00:00')));
        $this->assertTrue($cron->matches($this->at('2025-05-13 12:05:00')));
        $this->assertTrue($cron->matches($this->at('2025-05-13 12:55:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 12:03:00')));
    }

    public function test_exact_minute_and_hour(): void
    {
        $cron = new CronExpression('30 14 * * *');

        $this->assertTrue($cron->matches($this->at('2025-05-13 14:30:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 14:31:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 15:30:00')));
    }

    public function test_lists_and_ranges(): void
    {
        $cron = new CronExpression('15,45 9-17 * * *');

        $this->assertTrue($cron->matches($this->at('2025-05-13 09:15:00')));
        $this->assertTrue($cron->matches($this->at('2025-05-13 17:45:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 18:15:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 10:30:00')));
    }

    public function test_month_and_day_names(): void
    {
        $cron = new CronExpression('0 0 * jan-mar mon-fri');

        $this->assertTrue($cron->matches($this->at('2025-01-06 00:00:00'))); // Monday, January
        $this->assertFalse($cron->matches($this->at('2025-01-05 00:00:00'))); // Sunday
        $this->assertFalse($cron->matches($this->at('2025-04-07 00:00:00'))); // Monday, April
    }

    public function test_day_of_week_seven_is_sunday(): void
    {
        $cron = new CronExpression('0 0 * * 7');

        $this->assertTrue($cron->matches($this->at('2025-01-05 00:00:00'))); // Sunday
        $this->assertFalse($cron->matches($this->at('2025-01-06 00:00:00'))); // Monday
    }

    public function test_question_mark_is_treated_as_wildcard(): void
    {
        $cron = new CronExpression('0 0 ? * 1');

        $this->assertTrue($cron->matches($this->at('2025-01-06 00:00:00'))); // Monday
        $this->assertFalse($cron->matches($this->at('2025-01-07 00:00:00'))); // Tuesday
    }

    public function test_day_of_month_or_day_of_week_semantics(): void
    {
        $cron = new CronExpression('0 0 13 * 5');

        $this->assertTrue($cron->matches($this->at('2025-05-13 00:00:00'))); // 13th, Tuesday
        $this->assertTrue($cron->matches($this->at('2025-05-16 00:00:00'))); // Friday, 16th
        $this->assertFalse($cron->matches($this->at('2025-05-14 00:00:00'))); // Wednesday, 14th
    }

    public function test_aliases(): void
    {
        $hourly = new CronExpression('@hourly');
        $this->assertTrue($hourly->matches($this->at('2025-05-13 10:00:00')));
        $this->assertFalse($hourly->matches($this->at('2025-05-13 10:01:00')));

        $daily = new CronExpression('@daily');
        $this->assertTrue($daily->matches($this->at('2025-05-13 00:00:00')));
        $this->assertFalse($daily->matches($this->at('2025-05-13 00:01:00')));
    }

    public function test_range_with_step(): void
    {
        $cron = new CronExpression('1-10/2 * * * *');

        $this->assertTrue($cron->matches($this->at('2025-05-13 12:01:00')));
        $this->assertTrue($cron->matches($this->at('2025-05-13 12:09:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 12:02:00')));
        $this->assertFalse($cron->matches($this->at('2025-05-13 12:11:00')));
    }

    #[DataProvider('invalidExpressions')]
    public function test_invalid_expressions_throw(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CronExpression($expression);
    }

    public static function invalidExpressions(): array
    {
        return [
            'too few fields' => ['* * * *'],
            'too many fields' => ['* * * * * *'],
            'minute out of range' => ['60 * * * *'],
            'hour out of range' => ['* 24 * * *'],
            'zero step' => ['*/0 * * * *'],
            'day of month zero' => ['0 0 0 * *'],
            'unknown name' => ['* * * * funday'],
            'reversed range' => ['10-5 * * * *'],
        ];
    }

    public function test_is_valid(): void
    {
        $this->assertTrue(CronExpression::isValid('*/10 9-17 * * mon-fri'));
        $this->assertFalse(CronExpression::isValid('not a cron'));
    }
}
