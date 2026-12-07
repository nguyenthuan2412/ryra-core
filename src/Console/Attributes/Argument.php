<?php

namespace Ryra\Core\Console\Attributes;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class Argument
{
    public function __construct(public string $description = '') {}
}