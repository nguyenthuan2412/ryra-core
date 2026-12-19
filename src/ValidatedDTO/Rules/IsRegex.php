<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\ValidatedDTO;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsRegex extends Rule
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

        return (bool) \preg_match($this->pattern, (string) $value);
    }
}