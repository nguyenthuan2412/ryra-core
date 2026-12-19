<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Traits\SizeTrait;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Min extends Rule
{
    use SizeTrait;

    public function __construct(
        protected float $min,
        protected string $message = 'The :attribute minimum is :min'
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        $size = $this->resolveSize($value);

        return $size !== null && $size >= $this->min;
    }
}
