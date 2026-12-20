<?php

namespace Ryra\Core\Schedule;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Minute-precision cron expression (5 fields): minute hour day-of-month month day-of-week.
 *
 * Supports `*`, `?`, lists (`,`), ranges (`-`), steps (`/`), month/day names
 * (`jan-dec`, `sun-sat`), day-of-week `7` as Sunday, and the common aliases
 * (`@yearly`, `@annually`, `@monthly`, `@weekly`, `@daily`, `@midnight`,
 * `@hourly`, `@every_minute`).
 */
class CronExpression
{
    private const ALIASES = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
        '@every_minute' => '* * * * *',
    ];

    private const MONTH_NAMES = [
        'jan' => 1,
        'feb' => 2,
        'mar' => 3,
        'apr' => 4,
        'may' => 5,
        'jun' => 6,
        'jul' => 7,
        'aug' => 8,
        'sep' => 9,
        'oct' => 10,
        'nov' => 11,
        'dec' => 12,
    ];

    private const DAY_NAMES = [
        'sun' => 0,
        'mon' => 1,
        'tue' => 2,
        'wed' => 3,
        'thu' => 4,
        'fri' => 5,
        'sat' => 6,
    ];

    /** @var array<int, true> */
    private array $minutes;

    /** @var array<int, true> */
    private array $hours;

    /** @var array<int, true> */
    private array $daysOfMonth;

    /** @var array<int, true> */
    private array $months;

    /** @var array<int, true> */
    private array $daysOfWeek;

    private bool $dayOfMonthUnrestricted;

    private bool $dayOfWeekUnrestricted;

    public function __construct(private readonly string $expression)
    {
        $normalized = \strtolower(\trim($expression));
        if (isset(self::ALIASES[$normalized])) {
            $normalized = self::ALIASES[$normalized];
        }

        $fields = \preg_split('/\s+/', $normalized);
        if ($fields === false || \count($fields) !== 5) {
            throw new InvalidArgumentException(
                "Invalid cron expression \"{$expression}\": expected 5 fields (minute hour day-of-month month day-of-week)."
            );
        }

        [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = $fields;

        $this->minutes = $this->parseField($minute, 0, 59, [], $expression);
        $this->hours = $this->parseField($hour, 0, 23, [], $expression);
        $this->daysOfMonth = $this->parseField($dayOfMonth, 1, 31, [], $expression);
        $this->months = $this->parseField($month, 1, 12, self::MONTH_NAMES, $expression);
        $this->daysOfWeek = $this->normalizeDaysOfWeek(
            $this->parseField($dayOfWeek, 0, 7, self::DAY_NAMES, $expression)
        );

        $this->dayOfMonthUnrestricted = $dayOfMonth === '?' || \str_starts_with($dayOfMonth, '*');
        $this->dayOfWeekUnrestricted = $dayOfWeek === '?' || \str_starts_with($dayOfWeek, '*');
    }

    public static function isValid(string $expression): bool
    {
        try {
            new static($expression);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function getExpression(): string
    {
        return $this->expression;
    }

    public function matches(DateTimeInterface $date): bool
    {
        if (!isset($this->minutes[(int) $date->format('i')])) {
            return false;
        }

        if (!isset($this->hours[(int) $date->format('G')])) {
            return false;
        }

        if (!isset($this->months[(int) $date->format('n')])) {
            return false;
        }

        $dayOfMonthMatches = isset($this->daysOfMonth[(int) $date->format('j')]);
        $dayOfWeekMatches = isset($this->daysOfWeek[(int) $date->format('w')]);

        // Standard cron semantics: when both day fields are restricted, either may match.
        if (!$this->dayOfMonthUnrestricted && !$this->dayOfWeekUnrestricted) {
            return $dayOfMonthMatches || $dayOfWeekMatches;
        }

        return $dayOfMonthMatches && $dayOfWeekMatches;
    }

    /**
     * @param array<string, int> $names
     * @return array<int, true>
     */
    private function parseField(string $field, int $min, int $max, array $names, string $expression): array
    {
        $field = $this->replaceNames(\trim($field), $names, $expression);
        if ($field === '') {
            throw new InvalidArgumentException("Invalid cron expression \"{$expression}\": empty field.");
        }

        $values = [];

        foreach (\explode(',', $field) as $part) {
            $part = \trim($part);
            if ($part === '') {
                throw new InvalidArgumentException("Invalid cron expression \"{$expression}\": empty list item.");
            }

            $step = 1;
            $hasStep = false;
            if (\str_contains($part, '/')) {
                [$part, $stepValue] = \explode('/', $part, 2);
                if (!\ctype_digit($stepValue) || (int) $stepValue < 1) {
                    throw new InvalidArgumentException(
                        "Invalid cron expression \"{$expression}\": invalid step \"{$stepValue}\"."
                    );
                }
                $step = (int) $stepValue;
                $hasStep = true;
            }

            if ($part === '*' || $part === '?') {
                $start = $min;
                $end = $max;
            } elseif (\str_contains($part, '-')) {
                [$startValue, $endValue] = \explode('-', $part, 2);
                $start = $this->parseNumber($startValue, $min, $max, $expression);
                $end = $this->parseNumber($endValue, $min, $max, $expression);
                if ($start > $end) {
                    throw new InvalidArgumentException(
                        "Invalid cron expression \"{$expression}\": range \"{$part}\" is reversed."
                    );
                }
            } else {
                $start = $this->parseNumber($part, $min, $max, $expression);
                $end = $hasStep ? $max : $start;
            }

            for ($value = $start; $value <= $end; $value += $step) {
                $values[$value] = true;
            }
        }

        return $values;
    }

    private function parseNumber(string $value, int $min, int $max, string $expression): int
    {
        if (!\ctype_digit($value)) {
            throw new InvalidArgumentException(
                "Invalid cron expression \"{$expression}\": invalid value \"{$value}\"."
            );
        }

        $number = (int) $value;
        if ($number < $min || $number > $max) {
            throw new InvalidArgumentException(
                "Invalid cron expression \"{$expression}\": value {$number} is outside {$min}-{$max}."
            );
        }

        return $number;
    }

    /**
     * @param array<string, int> $names
     */
    private function replaceNames(string $field, array $names, string $expression): string
    {
        if ($names === [] || !\preg_match('/[a-z]/', $field)) {
            return $field;
        }

        // Digits are part of the name: "jan1" must not become "11" (November).
        $replaced = \preg_replace_callback('/[a-z0-9]*[a-z][a-z0-9]*/', function (array $matches) use ($names, $expression): string {
            $name = $matches[0];
            if (!isset($names[$name])) {
                throw new InvalidArgumentException(
                    "Invalid cron expression \"{$expression}\": unknown name \"{$name}\"."
                );
            }

            return (string) $names[$name];
        }, $field);

        return $replaced ?? $field;
    }

    /**
     * @param array<int, true> $values
     * @return array<int, true>
     */
    private function normalizeDaysOfWeek(array $values): array
    {
        if (isset($values[7])) {
            unset($values[7]);
            $values[0] = true;
        }

        \ksort($values);

        return $values;
    }
}
