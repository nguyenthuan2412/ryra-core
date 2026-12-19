<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsIn extends Rule
{
    public function __construct(
        protected array $allowedValues,
        protected bool $strict = false,
        protected string $message = 'The :attribute is not allowed :allowedValues'
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        if ($this->strict) {
            return \in_array($value, $this->allowedValues, true);
        }

        return \array_any($this->allowedValues, fn($item) => $this->looselyEquals($value, $item));
    }

    protected function renderAllowedValuesText(): string
    {
        return $this->implodeValues($this->allowedValues);
    }
}