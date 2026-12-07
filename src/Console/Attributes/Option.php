<?php

namespace Ryra\Core\Console\Attributes;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class Option
{
    public function __construct(
        public string $description = '',
        public array|string|null $shortcut = null
    ) {}
}