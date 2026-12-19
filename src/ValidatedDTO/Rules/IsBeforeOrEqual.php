<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Traits\DateCompareTrait;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsBeforeOrEqual extends Rule
{
    use DateCompareTrait;

    /**
     * @param string $time Name of another field, or a date (`2024-12-31`, `now`, `+1 week`)
     * @param string|null $format Format of the field values, e.g. `d/m/Y`
     */
    public function __construct(
        protected string $time,
        protected string $message = 'The :attribute must be a date before or equal to :time.',
        protected ?string $format = null
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        $result = $this->compareDate($value, $values, $this->time, $this->format);

        return $result !== null && $result <= 0;
    }
}
