<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsNotRegex extends Rule
{
    public function __construct(
        protected string $pattern,
        protected string $message = 'The :attribute is not valid format'
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        if (\is_array($value) || (\is_object($value) && !$value instanceof \Stringable)) {
            return false;
        }

        // false means the value cannot be checked, e.g. invalid UTF-8 with the `u` modifier.
        return \preg_match($this->pattern, (string) $value) === 0;
    }
}