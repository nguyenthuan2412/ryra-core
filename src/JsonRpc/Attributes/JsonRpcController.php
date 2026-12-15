<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class JsonRpcController
{
    public function __construct(
        public readonly string $namespace = '',
        public readonly string $separator = '.',
    ) {}

    public function prefix(): string
    {
        $separator = $this->separator !== '' ? $this->separator : '.';

        return \trim(\trim($this->namespace), $separator);
    }

    public function methodName(string $name): string
    {
        $separator = $this->separator !== '' ? $this->separator : '.';
        $prefix = $this->prefix();
        $name = \ltrim($name, $separator);

        return $prefix === '' ? $name : $prefix . $separator . $name;
    }
}
