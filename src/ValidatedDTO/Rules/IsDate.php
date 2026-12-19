<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\Date\Date;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Traits\DateTrait;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsDate extends Rule
{
    use DateTrait;

    public function __construct(
        protected string $format = 'Y-m-d',
        protected string $message = 'The :attribute is not valid date format.',
        protected bool $transform = false
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        $parts = \is_string($value) ? $this->parseDateParts($value, $this->format) : null;
        if ($parts === null) {
            return false;
        }

        if ($this->transform) {
            $value = Date::createFromFormat($this->format, $value);
            if ($parts['hour'] === false) {
                // PHP fills the time missing from the format with the current one.
                $value = $value->startOfDay();
            }
        }

        return true;
    }
}
