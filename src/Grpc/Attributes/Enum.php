<?php

namespace Ryra\Core\Grpc\Attributes;

use Attribute;

/**
 * Custom enum (int-backed) when generating .proto.
 *
 * - prefix: prefix the enum name to the value name (USER_STATUS_ACTIVE) according to protobuf's style guide.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Enum
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $package = null,
        public readonly bool $prefix = true,
        public readonly ?string $comment = null,
    ) {}
}
