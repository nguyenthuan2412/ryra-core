<?php

namespace Ryra\Core\ValidatedDTO\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use Ryra\Core\Collection\Arr;

trait DateCompareTrait
{
    use DateTrait;

    /**
     * Compare the value with a field of the DTO, or with a date when no field has that name.
     *
     * @param string|null $format Format of the field values, null means any format PHP understands
     * @return int|null Negative, zero or positive, null when one of them is not a date
     */
    protected function compareDate(mixed $value, array $values, string $fieldOrDate, ?string $format): ?int
    {
        $date = $this->parseDate($value, $format);
        if (\array_key_exists($fieldOrDate, $values) || Arr::has($values, $fieldOrDate)) {
            $other = $this->parseDate(Arr::get($values, $fieldOrDate), $format);
        } else {
            try {
                $other = new DateTimeImmutable($fieldOrDate);
            } catch (\Exception) {
                // e.g. a typed property without value is not in the values
                $other = null;
            }
        }

        return $date === null || $other === null ? null : $date <=> $other;
    }

    private function parseDate(mixed $value, ?string $format): ?DateTimeInterface
    {
        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        if (!\is_string($value) || $this->parseDateParts($value, $format) === null) {
            return null;
        }

        // "!" resets the fields missing from the format, instead of using the current time.
        return $format === null
            ? new DateTimeImmutable($value)
            : (DateTimeImmutable::createFromFormat("!$format", $value) ?: null);
    }
}
