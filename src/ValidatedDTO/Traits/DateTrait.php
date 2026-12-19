<?php

namespace Ryra\Core\ValidatedDTO\Traits;

trait DateTrait
{
    /**
     * Parse a date, null when it is not one.
     *
     * PHP rolls an impossible date over (2024-02-30 => 2024-03-01) and only reports a warning.
     *
     * @param string|null $format Null means any format PHP understands, but the day, month and year are required
     */
    protected function parseDateParts(string $value, ?string $format): ?array
    {
        if (\str_contains($value, "\0")) {
            return null;
        }

        $parts = $format === null ? \date_parse($value) : \date_parse_from_format($format, $value);
        if ($parts['error_count'] > 0 || \array_intersect(
            $parts['warnings'],
            ['The parsed date was invalid', 'The parsed time was invalid']
        )) {
            return null;
        }

        // "tomorrow" or "10:00" depend on the current date
        $isComplete = $parts['year'] !== false && $parts['month'] !== false && $parts['day'] !== false;

        return $format !== null || $isComplete ? $parts : null;
    }
}
