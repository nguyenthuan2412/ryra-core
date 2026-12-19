<?php

namespace Ryra\Core\ValidatedDTO\Rules;

use Attribute;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;

#[Attribute(Attribute::TARGET_PROPERTY)]
class IsDistinct extends Rule
{
    public function __construct(
        protected bool $strict = false,
        protected bool $ignoreCase = false,
        protected string $message = 'The :attribute field has a duplicate value.'
    ) {}

    public function check(mixed &$value, array &$values, Property $property): bool
    {
        if (!\is_array($value)) {
            return false;
        }

        // Work on a copy, the rule must not change the value of the DTO.
        $list = \array_values($value);
        if ($this->ignoreCase) {
            $list = \array_map(fn($item) => \is_string($item) ? \mb_strtolower($item) : $item, $list);
        }

        if (!$this->strict && \array_all($list, fn($item) => $item === null || \is_scalar($item))) {
            return \count($list) === \count(\array_unique(\array_map(\strval(...), $list)));
        }

        foreach ($list as $index => $item) {
            if (\in_array($item, \array_slice($list, $index + 1), $this->strict)) {
                return false;
            }
        }

        return true;
    }
}