<?php

namespace Ryra\Core\Grpc\Attributes;

use Attribute;

/**
 * Mark a class as protobuf message.
 *
 * - name: message name in the .proto file (default is class name).
 * - package: package proto. If left blank, the message will belong to the package of the first service that uses it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Message
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $package = null,
        public readonly ?string $comment = null,
    ) {}
}
