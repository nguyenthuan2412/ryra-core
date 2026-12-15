<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
class JsonRpcMethod
{
    public function __construct(
        public readonly ?string $description = null,
    ) {}
}
