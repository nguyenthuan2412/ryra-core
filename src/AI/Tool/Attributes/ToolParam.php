<?php

namespace Ryra\Core\AI\Tool\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER)]
class ToolParam
{
    /**
     * @param array<int, string|int|float>|null $enum Limits on valid values.
     */
    public function __construct(
        public readonly string $description = '',
        public readonly ?array $enum = null,
    ) {}
}
