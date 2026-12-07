<?php

namespace Ryra\Core\Console\Attributes;

#[\Attribute(\Attribute::TARGET_CLASS)]
class AsCommand
{
    public function __construct(
        public string $name,
        public ?string $description = null,
        public array $aliases = [],
        public bool $hidden = false,
        public ?string $help = null,
        public array $usages = [],
    ) {}
}