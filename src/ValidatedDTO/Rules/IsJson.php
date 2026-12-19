<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsJson extends Rule
{
    public function __construct(
        protected string $message = 'The :attribute must be a valid JSON string',
        protected bool $transform = false
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        if (!\is_string($value)) {
            return false;
        }

        if (!\json_validate($value)) {
            return false;
        }

        if ($this->transform) {
            $value = \json_decode($value);
        }

        return true;
    }
}