<?php

namespace Ryra\Core\Grpc\Attributes;

use Attribute;

/**
 * Mark the class (or interface) as a gRPC service.
 *
 * Every public method declared in the class becomes rpc,
 * Use #[Rpc] to customize or #[Ignore] to ignore.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Service
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly string $package = 'app',
        public readonly ?string $comment = null,
    ) {}
}
