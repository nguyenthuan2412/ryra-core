<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\Collection\Arr;
use Ryra\Core\ValidatedDTO\Property;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsRequiredWhen extends IsRequired
{
    public function __construct(
        protected string|\Closure $field,
        protected array $values = [],
        protected string $message = 'The :attribute is required'
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        if (
            \is_string($this->field)
            && $this->matches(Arr::get($values, $this->field))
        ) {
            return parent::check($value, $values, $property);
        }

        if ($this->field instanceof \Closure && ($this->field)()) {
            return parent::check($value, $values, $property);
        }

        return true;
    }

    private function matches(mixed $other): bool
    {
        // An object (enum, uploaded file) cannot be compared loosely with a scalar.
        return \in_array($other, $this->values, \is_object($other));
    }
}
